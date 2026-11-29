<?php

defined('ABSPATH') || exit;

/**
 * WooCommerce's actions for an order's new status, watched. WooCommerce runs
 * them (the emails, the stock, the downloads and whatever other plugins add)
 * even when the database refused the status: here they begin only once it is
 * saved.
 *
 * A payment's actions run once, ever. What has begun and what had its turn is
 * kept in the options table, under the order's name and past any cache, until
 * the payment is recorded: another plugin may fail in the middle of them, or
 * end the request. An option rather than the order's meta, since saving that
 * there would save the order again in the middle of its own change.
 */
class Orboni_WC_Actions
{
    private const OPTION = 'orboni_wc_actions_';

    private const BEGUN = 'begun';

    private const CHANGED = 'changed';

    private const DONE = 'done';

    private const TOLD = 'told';

    /**
     * WooCommerce's own steps for a paid order. It keeps by its own marks
     * which of them an order has had, so each can be asked for again.
     */
    private const STEPS = [
        'wc_downloadable_product_permissions', 'wc_maybe_reduce_stock_levels', 'wc_update_total_sales_counts',
        'wc_update_coupon_usage_counts', 'wc_release_stock_for_order', 'wc_paying_customer',
    ];

    /** @var int */
    private $order_id;

    /** @var bool */
    private $paying;

    /** @var string */
    private $from = '';

    /** @var string */
    private $to = '';

    /** @var bool whether the new status was in the database when its actions were about to begin */
    private $saved = false;

    /** @var list<array{0: string, 1: callable, 2: int}> */
    private $watching = [];

    private function __construct($order_id, $paying)
    {
        $this->order_id = (int) $order_id;
        $this->paying = $paying;
    }

    /**
     * The order's status changed.
     *
     * @param  WC_Order  $order  as the database has it
     * @return bool whether the database has it
     *
     * @throws Throwable another plugin's error: WooCommerce catches its exceptions only
     */
    public static function change(WC_Order $order, $status)
    {
        $actions = new self($order->get_id(), false);
        $actions->watch($order->get_status('edit'), $status);
        try {
            $order->update_status($status);
        } catch (Throwable $e) {
            if (! $actions->saved) {
                throw $e;
            }
            Orboni_WC_Log::error(sprintf('Order %d: another plugin failed on its change to %s: %s', $order->get_id(), $status, $e->getMessage()));
        } finally {
            $actions->unwatch();
        }

        return $actions->saved;
    }

    /**
     * The order marked paid, as WooCommerce does it: {@see begun()} tells
     * whether it was saved, and {@see stopped()} whether its actions ran to
     * their end.
     *
     * @param  WC_Order  $order  as the database has it
     *
     * @throws Throwable another plugin's error: WooCommerce catches its exceptions only
     */
    public static function pay(WC_Order $order, $transaction)
    {
        $actions = new self($order->get_id(), true);
        $from = $order->get_status('edit');
        $learn = static function ($status, $order_id = 0) use ($actions, $from) {
            if ((int) $order_id === $actions->order_id && ! $actions->watching) {
                $actions->watch($from, self::registered($status) ? self::bare($status) : 'pending');
            }

            return $status;
        };
        // The last word on the status a paid order gets.
        add_filter('woocommerce_payment_complete_order_status', $learn, PHP_INT_MAX, 2);
        try {
            $order->payment_complete($transaction);
        } finally {
            remove_filter('woocommerce_payment_complete_order_status', $learn, PHP_INT_MAX);
            $actions->unwatch();
        }
    }

    /**
     * The actions of a payment that was saved, when the request ended before
     * any of them began: as WooCommerce runs them.
     *
     * @param  WC_Order  $order  as the database has it
     * @param  string  $from  its status before it was paid
     *
     * @throws Throwable what stopped them
     */
    public static function run(WC_Order $order, $from)
    {
        $id = $order->get_id();
        $to = $order->get_status('edit');
        $actions = new self($id, true);
        $actions->watch($from, $to);
        // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- WooCommerce's own, as WC_Order::status_transition() and payment_complete() have them.
        try {
            if ($from !== $to) {
                try {
                    do_action('woocommerce_order_status_'.$to, $id, $order, ['from' => $from, 'to' => $to, 'note' => false, 'manual' => false]);
                    do_action('woocommerce_order_status_'.$from.'_to_'.$to, $id, $order);
                    do_action('woocommerce_order_status_changed', $id, $from, $to, $order);
                    if (in_array($from, (array) apply_filters('woocommerce_valid_order_statuses_for_payment', ['pending', 'failed'], $order), true)
                        && in_array($to, wc_get_is_paid_statuses(), true)) {
                        do_action('woocommerce_order_payment_status_changed', $id, $order);
                    }
                } catch (Throwable $e) {
                    // As WooCommerce does, the payment's own actions still run; unless none has begun, which stops them too.
                    Orboni_WC_Log::error(sprintf('Order %d: another plugin stopped the actions of its new status: %s', $id, $e->getMessage()));
                }
            }
            do_action('woocommerce_payment_complete', $id, $order->get_transaction_id());
        } finally {
            $actions->unwatch();
        }
        // phpcs:enable
    }

    /** Whether a payment's actions began: the order was saved as paid then. */
    public static function begun($order_id)
    {
        return in_array(self::BEGUN, self::kept($order_id)['marks'], true);
    }

    /** Whether they began for an order whose status the payment does not change, as another plugin can have it. */
    public static function without_change($order_id)
    {
        $kept = self::kept($order_id);

        return in_array(self::BEGUN, $kept['marks'], true) && $kept['from'] === $kept['to'];
    }

    /** Whether they began and did not all run. */
    public static function stopped($order_id)
    {
        $kept = self::kept($order_id);

        return in_array(self::BEGUN, $kept['marks'], true)
            && (! in_array(self::DONE, $kept['marks'], true) || ($kept['from'] !== $kept['to'] && ! in_array(self::CHANGED, $kept['marks'], true)));
    }

    /**
     * After actions that stopped, which are not run again: WooCommerce's own
     * steps, the emails whose turn had not come, and a note. A step or an
     * email the store switched off, by unhooking it, stays off.
     *
     * @param  WC_Order  $order  as the database has it
     *
     * @throws RuntimeException when what was done could not be kept
     */
    public static function finish(WC_Order $order)
    {
        $id = $order->get_id();
        $kept = self::kept($id);
        if (! in_array(self::TOLD, $kept['marks'], true)) {
            self::mark($id, self::TOLD);
            $order->add_order_note(__('Another plugin, or the server, stopped the actions for this payment before all of them had run. They are not run again, so that nothing is done twice. WooCommerce\'s own (the stock, the downloads and the order emails) were then done apart: check what your other plugins add to a paid order, such as a licence key or an export.', 'orboni-for-woocommerce'));
            Orboni_WC_Log::error(sprintf('Order %d: the actions of its payment stopped before their end.', $id));
        }

        $status = 'woocommerce_order_status_'.$kept['to'];
        foreach (self::STEPS as $step) {
            if (has_action($status, $step) !== false || has_action('woocommerce_payment_complete', $step) !== false) {
                self::apart($id, $step, static function () use ($step, $id) {
                    $step($id);
                });
            }
        }

        foreach ($kept['from'] === $kept['to'] ? [] : [$status, 'woocommerce_order_status_'.$kept['from'].'_to_'.$kept['to']] as $hook) {
            $emails = has_action($hook, ['WC_Emails', 'send_transactional_email']) !== false || has_action($hook, ['WC_Emails', 'queue_transactional_email']) !== false;
            if ($emails && ! in_array($hook, self::kept($id)['marks'], true)) {
                self::mark($id, $hook);
                self::apart($id, $hook, static function () use ($hook, $id, $order) {
                    WC()->payment_gateways();
                    WC()->shipping();
                    WC()->mailer();
                    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- WooCommerce's own, as WC_Emails::send_transactional_email() has it.
                    do_action($hook.'_notification', $id, $order);
                });
            }
        }
    }

    /** The payment is recorded, or taken back: nothing of its actions is left to do. */
    public static function forget($order_id)
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- see kept().
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s", self::OPTION.(int) $order_id));
    }

    /** Whether WooCommerce knows this order status; it takes any other for "pending". */
    public static function registered($status)
    {
        return array_key_exists('wc-'.self::bare($status), wc_get_order_statuses()) || in_array(self::bare($status), ['auto-draft', 'trash'], true);
    }

    private static function bare($status)
    {
        return strpos((string) $status, 'wc-') === 0 ? substr((string) $status, 3) : (string) $status;
    }

    private static function apart($order_id, $what, callable $step)
    {
        try {
            $step();
        } catch (Throwable $e) {
            Orboni_WC_Log::error(sprintf('Order %d: %s failed after its actions had stopped: %s', $order_id, $what, $e->getMessage()));
        }
    }

    private function watch($from, $to)
    {
        $this->from = $from;
        $this->to = $to;
        $status = 'woocommerce_order_status_'.$to;

        $this->on($status, [$this, 'begins'], PHP_INT_MIN);
        if (! $this->paying) {
            return;
        }

        foreach ([$status, 'woocommerce_order_status_'.$from.'_to_'.$to] as $hook) {
            $passed = function ($order_id = 0) use ($hook) {
                $this->passed($order_id, $hook);
            };
            // WooCommerce sends the email, or puts it off, at 10.
            $this->on($hook, $passed, 11);
            $this->on($hook.'_notification', $passed, PHP_INT_MIN);
        }
        $this->on('woocommerce_order_status_changed', function ($order_id = 0, $was = '', $is = '') {
            if ($was === $this->from && $is === $this->to) {
                $this->passed($order_id, self::CHANGED);
            }
        }, PHP_INT_MAX, 3);
        $this->on('woocommerce_payment_complete', [$this, 'payment_begins'], PHP_INT_MIN);
        $this->on('woocommerce_payment_complete', function ($order_id = 0) {
            $this->passed($order_id, self::DONE);
        }, PHP_INT_MAX);
    }

    private function on($hook, callable $listener, $priority, $arguments = 1)
    {
        add_action($hook, $listener, $priority, $arguments);
        $this->watching[] = [$hook, $listener, $priority];
    }

    private function unwatch()
    {
        foreach ($this->watching as [$hook, $listener, $priority]) {
            remove_action($hook, $listener, $priority);
        }
        $this->watching = [];
    }

    /**
     * Before the first action of the order's new status.
     *
     * @throws RuntimeException WooCommerce catches it and runs none of them
     */
    public function begins($order_id)
    {
        if ((int) $order_id !== $this->order_id || $this->saved) {
            return;
        }

        $order = Orboni_WC_Order_Sync::fresh($this->order_id);
        if (! $order || $order->get_status('edit') !== $this->to) {
            throw new RuntimeException('The order\'s new status was not saved: its actions are not run.');
        }
        if ($this->paying) {
            $this->keep_begun();
        }
        $this->saved = true;
    }

    /**
     * Before the first action of its payment, which WooCommerce runs after
     * those of the new status, whatever came of them.
     *
     * @throws RuntimeException WooCommerce catches it and runs none of them
     */
    public function payment_begins($order_id)
    {
        if ((int) $order_id !== $this->order_id || $this->saved) {
            return;
        }
        if ($this->from !== $this->to) {
            throw new RuntimeException('The order was not saved as paid: the actions of its payment are not run.');
        }

        $this->keep_begun();
        $this->saved = true;
    }

    /** @throws RuntimeException when it was not saved */
    private function keep_begun()
    {
        self::keep($this->order_id, ['from' => $this->from, 'to' => $this->to, 'marks' => [self::BEGUN]]);
    }

    private function passed($order_id, $mark)
    {
        if ((int) $order_id !== $this->order_id || ! $this->saved) {
            return;
        }
        try {
            self::mark($this->order_id, $mark);
        } catch (RuntimeException $e) {
            Orboni_WC_Log::error(sprintf('Order %d: %s', $this->order_id, $e->getMessage()));
        }
    }

    /** @throws RuntimeException when it was not saved */
    private static function mark($order_id, $mark)
    {
        $kept = self::kept($order_id);
        if (! in_array($mark, $kept['marks'], true)) {
            $kept['marks'][] = $mark;
            self::keep($order_id, $kept);
        }
    }

    /** @return array{from: string, to: string, marks: list<string>} */
    private static function kept($order_id)
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- how far an order's actions got is asked by another request than the one that died: past any cache.
        $kept = json_decode((string) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION.(int) $order_id)), true);
        if ((string) $wpdb->last_error !== '') {
            throw new RuntimeException('How far the order\'s actions got could not be read.');
        }

        return is_array($kept) ? $kept : ['from' => '', 'to' => '', 'marks' => []];
    }

    /**
     * @param  array{from: string, to: string, marks: list<string>}  $kept
     *
     * @throws RuntimeException when it was not saved
     */
    private static function keep($order_id, array $kept)
    {
        global $wpdb;

        $value = (string) wp_json_encode($kept);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- see kept().
        $saved = $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)", self::OPTION.(int) $order_id, $value));
        if ($saved === false) {
            throw new RuntimeException('How far the order\'s actions got was not saved.');
        }
    }
}
