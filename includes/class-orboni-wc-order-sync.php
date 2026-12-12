<?php

use Automattic\WooCommerce\Caches\OrderCache;
use Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore;
use Automattic\WooCommerce\Utilities\OrderUtil;

defined('ABSPATH') || exit;

/**
 * An Orboni checkout session, read back, onto its WooCommerce order. The one
 * place an order changes for a payment: the webhook, the "order received"
 * page and the scheduled check all come here with the session as Orboni
 * shows it now, so the order follows the payment whatever arrives first,
 * twice or out of order.
 *
 * - complete + paid → `payment_complete()` (processing, or completed for
 *   orders WooCommerce completes itself);
 * - on its way (processing), short of the amount (partially_paid) or held
 *   for the merchant's review (held) → on hold, with what happened; if that
 *   payment is gone, back to pending, with a note and one email to the
 *   site's admin;
 * - expired with nothing paid → cancelled, if it is still the order's own
 *   session, it ran out by itself (not closed by its back link) and the
 *   order still waits for it; a payment that arrives late then pays it;
 * - cancelled otherwise (an admin, WooCommerce's time limit, the buyer), in
 *   the trash or deleted for good → its pages that can still be paid, with
 *   no money on its way, are closed at Orboni ({@see close_pages()});
 * - paid (by one of its pages, another gateway or by hand) → its other pages
 *   that nobody may be paying are closed at Orboni once the request ends
 *   ({@see close_later()}); money held or part paid on one of them is noted,
 *   with one email ({@see money_elsewhere()});
 * - a paid order set back to a status that waits, or cancelled, by a stale
 *   order screen or another change → a note and one email ({@see set_back()});
 * - a paid order is taken back to on hold only when Orboni says money that
 *   paid it left the chain: the webhook says it (`payment_reversed`), and so
 *   does the session (`review_reason`), in case that was lost. Paid in full
 *   again → the status it had. Nothing else downgrades it.
 *
 * WooCommerce does not say when the database refuses a change, and another
 * plugin can stop it in the middle. {@see META_STEP} keeps how far the order
 * got, so a later call does what is left and reads it back from the
 * database, and an order that got there is left to the store's admins.
 */
class Orboni_WC_Order_Sync
{
    /** What was last applied, by page: "status:payment_status". The same state twice adds no second note. */
    public const META_STATE = '_orboni_state';

    public const META_EXPIRES = '_orboni_expires_at';

    /**
     * How far the order's payment got, as {@see progress()} reads it. All of
     * it is one row: half of it saved would leave the order where no later
     * call goes on from.
     */
    public const META_STEP = '_orboni_step';

    /** "yes" for an order put on hold here, for a payment: one that waits for a bank transfer is not ours to move. */
    public const META_HELD = '_orboni_held';

    /** What the site's admin was emailed about, by reason: each reason once. */
    public const META_ALERTED = '_orboni_alerted';

    /** The pages the back link left open for the coin chosen on them, said once each. */
    public const META_SPARED = '_orboni_spared';

    /**
     * An options row per close a busy request could not do, named with the
     * order and a token of its own (`orboni_wc_close_{order}_{token}`): a row
     * each, added and deleted by its name, never a list read and written
     * again, where two requests would lose one. The next read-back closes it.
     */
    public const CLOSE_OPTION = 'orboni_wc_close_';

    /** The pages a webhook's request kept to close, closed apart from it (an action of Action Scheduler's): its answer never waits on Orboni. */
    public const CLOSE_HOOK = 'orboni_wc_close_kept';

    /** Seconds after a webhook's request that its queued close runs: once that request has let the order's lock go. */
    private const CLOSE_DELAY = 60;

    /** Seconds after its end that a page with a coin chosen is spared from a cancel that is not the store's own: a transfer sent from an exchange may take that long to be seen. */
    private const COIN_SECONDS = 3600;

    /** The pages a cancel left open for the coin chosen on them, by page, with their end: a read-back closes each an hour after it ({@see close_spared()}). */
    public const META_CANCEL_SPARED = '_orboni_cancel_spared';

    /**
     * The order's pages read with a coin chosen on them, by page, with their
     * end ({@see coin_seen()}): while one is open or ended less than an hour
     * ago, the order is not cancelled for a page that ran out ({@see holder()}).
     */
    public const META_COINS = '_orboni_coins';

    /** The order's current page that ran out while another, or its coin, held the order: a read-back cancels it once nothing does ({@see release_held()}). */
    public const META_WAIT = '_orboni_wait';

    /** @var array<string, true> the pages read in this request, or found gone */
    private static $read_now = [];

    /** @var array<string, true> the pages this request tried to read and could not */
    private static $unread = [];

    /** @var array<string, true> the pages read in this request with money on them, as read: what a step that failed may not have kept yet */
    private static $money_read = [];

    /** Whether an action of Action Scheduler's is running in this request ({@see by_store()}). */
    private static $in_queue = false;

    public const REVERSED = 'checkout.session.payment_reversed';

    public const EXTRA = 'checkout.session.extra_received';

    private const PAYING = 'paying';

    /** An admin moved the order on before its payment was recorded: only the payment is, and none of the actions run. */
    private const BY_HAND = 'by_hand';

    private const PAID = 'paid';

    private const REVERSING = 'reversing';

    private const REVERSED_STEP = 'reversed';

    private const PAYING_AGAIN = 'paying_again';

    /** The scheduled read-back (Action Scheduler, which WooCommerce ships). */
    public const CHECK_HOOK = 'orboni_wc_check_order';

    private const CHECK_GROUP = 'orboni';

    /**
     * Minutes after the session is made, then after it expires, that it is
     * read back. Orboni completes a payment that arrives up to a day after
     * its page expired (`late_watch_hours`, 24).
     */
    private const CHECK_AFTER_CREATED = [10];

    private const CHECK_AFTER_EXPIRY = [2, 30, 65, 180, 480, 1440, 1500];

    /** Hours after a page expired that Orboni may still complete a payment on it. */
    public const LATE_HOURS = 25;

    /**
     * Minutes after its page's end that WooCommerce's own cancelling of
     * unpaid orders waits: what was sent in time may still confirm. Not the
     * read-backs' last: stock is not held for a day, and a cancelled order's
     * pages are closed, so later money is held for the merchant's review.
     */
    private const KEEP_UNPAID_AFTER_EXPIRY = 65;

    /** Minutes after it is paid or taken back: its money may leave the chain, or come back. */
    private const CHECK_AFTER_PAID = [60, 360, 720, 1440, 2160, 2880];

    /** Minutes, at least, to the next read-back when one could not be done, and the days after the page's end they go on for. */
    private const CHECK_AGAIN = 15;

    private const CHECK_AGAIN_DAYS = 3;

    /**
     * A payment on its way or held for review is read back, further apart
     * the longer ago its page ended (at most this many minutes), for as long
     * as Orboni watches a transfer on its way (`pending_watch_days`).
     */
    private const WATCH_LONGEST = 720;

    private const WATCH_DAYS = 14;

    /** The order's newest pages that are read: a buyer may have paid an older one. */
    public const PAGES_READ = 10;

    /** Orboni's network keys as people write them; a network added later reads as its key. */
    private const CHAIN_NAMES = [
        'tron' => 'TRON', 'ethereum' => 'Ethereum', 'bsc' => 'BNB Chain', 'solana' => 'Solana', 'ton' => 'TON',
        'polygon' => 'Polygon', 'base' => 'Base', 'arbitrum' => 'Arbitrum', 'optimism' => 'Optimism',
        'avalanche' => 'Avalanche', 'bitcoin' => 'Bitcoin', 'litecoin' => 'Litecoin', 'dogecoin' => 'Dogecoin',
        'bitcoincash' => 'Bitcoin Cash', 'xrp' => 'XRP Ledger', 'stellar' => 'Stellar',
    ];

    /** @var int the order this plugin is cancelling because its page ran out with nothing paid */
    private static $running_out = 0;

    /** @var array<int, true> the orders whose pages this request has closed already: trashing or deleting one can tell it twice */
    private static $closing = [];

    /** @var array<int, true> the paid orders whose other pages are closed once the request ends */
    private static $later = [];

    /** @var array<int, true> the paid orders whose other pages were kept in this request, to be closed apart from it */
    private static $queued = [];

    /** @var bool whether this request is a webhook's, which Orboni waits for: nothing here asks Orboni anything more */
    private static $answering = false;

    /** @var bool */
    private static $hooked = false;

    /** @var array<string, true> the changes of a paid order said in this request: told by two hooks where orders are posts, said once */
    private static $set_back = [];

    /** The statuses an order paid is never said to be set back from: it was not paid there. */
    private const NOT_PAID = ['pending', 'on-hold', 'failed', 'cancelled', 'refunded', 'trash', 'draft', 'auto-draft', 'checkout-draft', 'new'];

    public static function register()
    {
        add_action(self::CHECK_HOOK, [self::class, 'check']);
        add_action(self::CLOSE_HOOK, [self::class, 'close_queued']);
        // A paid order set back, as an order screen opened before the payment and saved after it does.
        add_action('woocommerce_order_status_changed', [self::class, 'set_back'], 10, 4);
        // Where orders are posts, the order screen's save sets the post's status itself before WooCommerce's, which then tells nothing.
        add_action('transition_post_status', [self::class, 'post_status'], 10, 3);
        // Paid, through one of its pages, another gateway or by hand: its other pages are closed once the request ends.
        add_action('woocommerce_order_status_changed', [self::class, 'completed'], 10, 4);
        add_action('woocommerce_order_status_changed', [self::class, 'taken_up'], 10, 3);
        add_filter('woocommerce_cancel_unpaid_order', [self::class, 'keep_unpaid'], 10, 2);
        // An action of Action Scheduler's running (its runner may carry an admin's cookies): {@see by_store()}.
        add_action('action_scheduler_begin_execute', [self::class, 'in_queue']);
        add_action('action_scheduler_after_execute', [self::class, 'out_of_queue']);
        add_action('action_scheduler_failed_execution', [self::class, 'out_of_queue']);
        // However it was cancelled: by an admin, WooCommerce's own time limit, the buyer or another plugin.
        add_action('woocommerce_order_status_cancelled', [self::class, 'cancelled'], 10, 2);
        // The trash sets no status of its own: WooCommerce's way (its orders list where they have their own
        // tables, any $order->delete()), and WordPress's own list where orders are posts.
        add_action('woocommerce_trash_order', [self::class, 'trashed']);
        add_action('trashed_post', [self::class, 'trashed_post']);
        // Deleted for good, while the order's meta is still there: the same two ways, before WooCommerce's own clean-up.
        add_action('woocommerce_before_delete_order', [self::class, 'deleting'], 5, 2);
        add_action('before_delete_post', [self::class, 'deleting_post'], 5);
    }

    /**
     * The order and its meta as the database has them, past what this
     * request read before: another may have changed them since.
     *
     * @return WC_Order|null
     *
     * @throws RuntimeException when they could not be read
     */
    public static function fresh($order_id)
    {
        global $wpdb;

        $order_id = (int) $order_id;
        wc_get_container()->get(OrderCache::class)->remove($order_id);
        $tables = wc_get_container()->get(OrdersTableDataStore::class);
        if (method_exists($tables, 'clear_cached_data')) {
            // Newer WooCommerce can keep its tables' rows in the object cache as well.
            $tables->clear_cached_data([$order_id]);
        }
        wp_cache_delete(WC_Order::generate_meta_cache_key($order_id, 'orders'), 'orders');
        wp_cache_delete('order-items-'.$order_id, 'orders');
        // Where orders are posts.
        wp_cache_delete($order_id, 'posts');
        wp_cache_delete($order_id, 'post_meta');

        $order = wc_get_order($order_id);
        if ($order instanceof WC_Order) {
            $order->read_meta_data(true);
        }
        if ((string) $wpdb->last_error !== '') {
            throw new RuntimeException('The order could not be read.');
        }

        return $order instanceof WC_Order ? $order : null;
    }

    /** @return list<string> every session made for the order, the oldest first */
    public static function sessions(WC_Order $order)
    {
        $known = $order->get_meta(Orboni_WC_Gateway::META_SESSIONS);

        return is_array($known) ? array_values(array_filter($known, 'is_string')) : [];
    }

    /**
     * Whether the session is saved with the order, read from the database.
     *
     * @throws RuntimeException when it could not be read
     */
    public static function knows($order_id, $session_id)
    {
        $order = self::fresh($order_id);

        return $order && in_array($session_id, self::sessions($order), true);
    }

    /**
     * A new session saved with the order.
     *
     * @return WC_Order|null the order read back, when it has it
     *
     * @throws RuntimeException when it could not be read
     */
    public static function add_session($order_id, $session_id)
    {
        $order = self::fresh($order_id);
        if ($order) {
            $order = self::save($order_id, [Orboni_WC_Gateway::META_SESSIONS => array_values(array_unique(array_merge(self::sessions($order), [$session_id])))]);
        }

        return $order && in_array($session_id, self::sessions($order), true) ? $order : null;
    }

    /**
     * One of the order's sessions read back and applied, with the order to
     * itself: the webhook, the buyer's return and a check can land in the
     * same second, and a session or an order read before the lock could be
     * older than what another request has applied. A step that fails is
     * logged, and a later call goes on from it; the event is taken only
     * after them all.
     *
     * @return array{0: string, 1: array<string, mixed>|null} `applied`,
     *                                                        `duplicate` (an event already taken), `none` (no such order) or `gone`
     *                                                        (Orboni has no such session for this key); or, to be tried again,
     *                                                        `busy`, `unavailable` (Orboni did not answer) or `failed`. Then the
     *                                                        session, when it was read.
     */
    public static function sync($order_id, $session_id, $event = '', $event_id = '')
    {
        $order_id = (int) $order_id;
        $lock = 'orboni_wc_lock_'.$order_id;
        if (! Orboni_WC_Lock::take($lock)) {
            self::$unread[(string) $session_id] = true;
            unset(self::$read_now[(string) $session_id]);
            self::check_again($order_id);

            return ['busy', null];
        }

        $session = null;
        try {
            $order = self::fresh($order_id);
            if (! $order) {
                return ['none', null];
            }

            $taken = $order->get_meta(Orboni_WC_Webhook::META_EVENTS);
            $taken = is_array($taken) ? $taken : [];
            if ($event_id !== '' && in_array($event_id, $taken, true)) {
                return ['duplicate', null];
            }

            $read = self::read($session_id);
            if (is_wp_error($read) && ! Orboni_WC_Api::not_found($read)) {
                self::$unread[(string) $session_id] = true;
                unset(self::$read_now[(string) $session_id]);
            } else {
                self::$read_now[(string) $session_id] = true;
                unset(self::$unread[(string) $session_id]);
                if (is_array($read) && self::has_money($read)) {
                    self::$money_read[(string) $session_id] = true;
                } else {
                    unset(self::$money_read[(string) $session_id]);
                }
            }
            if (is_wp_error($read) && Orboni_WC_Api::not_found($read)) {
                // Not this key's (test and live switched, a site moved): asking again finds no more.
                Orboni_WC_Log::error(sprintf('Order %d: Orboni has no session %s for this key.', $order_id, $session_id));

                return ['gone', null];
            }
            if (is_wp_error($read)) {
                Orboni_WC_Log::error(sprintf('Order %d: could not read session %s: %s', $order_id, $session_id, $read->get_error_message()));
                self::check_again($order_id);

                return ['unavailable', null];
            }
            $session = $read;

            self::apply($order, $session, $event);
            self::keep_watching($order_id, $session);

            if ($event_id !== '') {
                $taken[] = $event_id;
                self::save($order_id, [Orboni_WC_Webhook::META_EVENTS => array_slice($taken, -Orboni_WC_Webhook::EVENTS_KEPT)]);
            }

            return ['applied', $session];
        } catch (Throwable $e) {
            Orboni_WC_Log::error(sprintf('Order %d, session %s: %s Tried again later.', $order_id, $session_id, $e->getMessage()));
            self::check_again($order_id);

            return ['failed', $session];
        } finally {
            Orboni_WC_Lock::release($lock);
        }
    }

    /** @return array<string, mixed>|WP_Error */
    private static function read($session_id)
    {
        $gateway = orboni_wc_gateway();

        return (new Orboni_WC_Api($gateway ? (string) $gateway->get_option('secret_key') : ''))->get_session($session_id);
    }

    /**
     * The buyer is back: the order's pages, the newest first, as far as the
     * one with money on it. One Orboni has not (`gone`) is passed over; one
     * that could not be read now stops it.
     *
     * @return array<string, mixed>|null that one
     */
    public static function returned(WC_Order $order)
    {
        foreach (array_reverse(array_slice(self::sessions($order), -self::PAGES_READ)) as $id) {
            [$result, $session] = self::sync($order->get_id(), $id);
            if ($session !== null && self::has_money($session)) {
                return $session;
            }
            if (in_array($result, ['busy', 'unavailable', 'failed'], true)) {
                return null;
            }
        }

        return null;
    }

    /**
     * Money arrived, or is on its way, on this session.
     *
     * @param  array<string, mixed>  $session
     */
    public static function has_money(array $session)
    {
        return in_array((string) ($session['payment_status'] ?? ''), ['processing', 'partially_paid', 'held', 'paid'], true);
    }

    /**
     * Whether money on this session keeps the order from a new payment page.
     * Short of the amount, or held, it does not once the order has followed
     * it: an admin settled it, then let the buyer pay again.
     *
     * @param  array<string, mixed>  $session
     */
    public static function pays(WC_Order $order, array $session)
    {
        return in_array((string) ($session['payment_status'] ?? ''), ['processing', 'paid'], true)
            || (self::has_money($session) && (self::states($order)[(string) ($session['id'] ?? '')] ?? '') !== self::state($session));
    }

    /**
     * Read-backs for a new session: the order is right even when no webhook
     * is set up and the buyer never comes back.
     */
    public static function schedule($order_id, $expires_at)
    {
        $times = [];
        foreach (self::CHECK_AFTER_CREATED as $minutes) {
            $times[] = time() + $minutes * MINUTE_IN_SECONDS;
        }
        foreach (self::CHECK_AFTER_EXPIRY as $minutes) {
            $times[] = (int) $expires_at + $minutes * MINUTE_IN_SECONDS;
        }
        self::schedule_at((int) $order_id, $times);
    }

    /** @param  list<int>  $times */
    private static function schedule_at($order_id, array $times)
    {
        try {
            $args = ['order_id' => $order_id];
            as_unschedule_all_actions(self::CHECK_HOOK, $args, self::CHECK_GROUP);
            foreach (array_unique($times) as $time) {
                as_schedule_single_action($time, self::CHECK_HOOK, $args, self::CHECK_GROUP);
            }
        } catch (Throwable $e) {
            // Action Scheduler throws when it cannot save one.
            Orboni_WC_Log::error(sprintf('Order %d: its checks could not be scheduled: %s', $order_id, $e->getMessage()));
        }
    }

    /** Seconds to the next read-back: a quarter of the time since the page ended, from CHECK_AGAIN minutes, at most `$longest`. */
    private static function back_off($since, $longest)
    {
        return (int) min(max(self::CHECK_AGAIN * MINUTE_IN_SECONDS, $since / 4), $longest);
    }

    /**
     * A read-back at `$at`, unless one comes sooner.
     *
     * @throws Throwable when Action Scheduler cannot save it
     */
    private static function add_check($order_id, $at)
    {
        $args = ['order_id' => (int) $order_id];
        // Not as_next_scheduled_action(): it answers for the check that is running now.
        $sooner = as_get_scheduled_actions([
            'hook' => self::CHECK_HOOK, 'args' => $args, 'group' => self::CHECK_GROUP, 'status' => ActionScheduler_Store::STATUS_PENDING,
            'date' => (int) $at, 'date_compare' => '<=', 'per_page' => 1,
        ], 'ids');
        if (! $sooner) {
            as_schedule_single_action((int) $at, self::CHECK_HOOK, $args, self::CHECK_GROUP);
        }
    }

    /**
     * Another read-back soon, after one that could not be done; further
     * apart the longer ago the newest page ended. For three days after it,
     * or, for a payment watched ({@see on_watch()}), for as long as it is
     * watched: a read that fails then is the only one left.
     */
    private static function check_again($order_id)
    {
        try {
            $order = wc_get_order($order_id);
            $past = time() - ($order instanceof WC_Order ? (int) $order->get_meta(self::META_EXPIRES) : 0);
            if ($order instanceof WC_Order && self::on_watch($order)) {
                self::watch($order_id, $past);
            } elseif ($past < self::CHECK_AGAIN_DAYS * DAY_IN_SECONDS) {
                self::add_check($order_id, time() + self::back_off($past, DAY_IN_SECONDS));
            }
        } catch (Throwable $e) {
            Orboni_WC_Log::error(sprintf('Order %d: another check could not be scheduled: %s', $order_id, $e->getMessage()));
        }
    }

    /**
     * A payment on its way, held for review, or part paid on a page still
     * open, for an order that still waits: read back again, further apart
     * the longer ago its page ended, for 14 days, so the order follows it
     * once it is final even when no webhook comes.
     *
     * @param  array<string, mixed>  $session  as just applied
     */
    private static function keep_watching($order_id, array $session)
    {
        if (! self::watched((string) ($session['status'] ?? ''), (string) ($session['payment_status'] ?? ''))) {
            return;
        }
        try {
            $order = self::fresh($order_id);
            if (! $order || ! self::belongs($order, $session) || ! self::waits($order)) {
                return;
            }
            self::watch($order_id, time() - (int) ($session['expires_at'] ?? 0));
        } catch (Throwable $e) {
            Orboni_WC_Log::error(sprintf('Order %d: the next check of session %s could not be scheduled: %s', $order_id, (string) ($session['id'] ?? ''), $e->getMessage()));
        }
    }

    /** A page in that state is watched: money on its way, held, or part paid while it is open. */
    private static function watched($status, $payment)
    {
        return in_array($payment, ['processing', 'held'], true) || ($payment === 'partially_paid' && $status === 'open');
    }

    /** It still waits for a payment of its pages: none paid it, and WooCommerce would take one. */
    private static function waits(WC_Order $order)
    {
        return self::paid_by($order) === '' && self::open($order);
    }

    /** One of the order's pages, as last applied, is watched, and the order still waits for it. */
    private static function on_watch(WC_Order $order)
    {
        foreach (self::states($order) as $state) {
            [$status, $payment] = explode(':', (string) $state) + ['', ''];
            if (self::watched($status, $payment)) {
                try {
                    $now = self::fresh($order->get_id());
                } catch (Throwable $e) {
                    // Not read now: as it was last seen.
                    return true;
                }

                return $now !== null && self::waits($now);
            }
        }

        return false;
    }

    /**
     * The next read-back of a watched payment, `$since` seconds after its
     * page ended (the newest page, after a read that failed): until
     * WATCH_DAYS after it.
     *
     * @throws Throwable when Action Scheduler cannot save it
     */
    private static function watch($order_id, $since)
    {
        if ($since < self::WATCH_DAYS * DAY_IN_SECONDS) {
            self::add_check($order_id, time() + self::back_off($since, self::WATCH_LONGEST * MINUTE_IN_SECONDS));
        }
    }

    /** A scheduled read-back: the order's pages, the oldest first; then the pages a busy request kept to close. */
    public static function check($order_id)
    {
        $gateway = orboni_wc_gateway();
        $order = wc_get_order($order_id);
        if (! $order instanceof WC_Order || ! $gateway || (string) $gateway->get_option('secret_key') === '') {
            return;
        }

        // What this read-back reads, apart from an earlier one in the same process (a queue runner works through many).
        self::$read_now = [];
        self::$unread = [];
        self::$money_read = [];
        foreach (array_slice(self::sessions($order), -self::PAGES_READ) as $id) {
            self::sync($order->get_id(), $id);
        }
        self::close_kept($order->get_id());
        self::close_spared($order->get_id());
        self::release_held($order->get_id());
    }

    /**
     * Paid, whoever paid it: one of its pages, another gateway, an admin.
     * Its other pages are closed once the request ends.
     *
     * @param  int  $order_id
     * @param  string  $from
     * @param  string  $to
     * @param  WC_Order|null  $order
     */
    public static function completed($order_id, $from, $to, $order = null)
    {
        $paid = (array) wc_get_is_paid_statuses();
        if (in_array((string) $to, $paid, true) && ! in_array((string) $from, $paid, true)) {
            self::close_later((int) $order_id, $order instanceof WC_Order ? $order : null);
        }
    }

    /**
     * The order's pages that nobody may be paying ({@see untouched()}),
     * closed at Orboni apart from the request that paid it, under the
     * order's lock: all but the page that paid it. Never a page with money
     * on its way, a coin chosen on it, or past its time: a second payment on
     * one of those is said ("paid as well"), with an email.
     *
     * A webhook's request asks Orboni nothing more (Orboni waits five
     * seconds for its answer, and counts the ones it does not get): the
     * pages are kept as a row ({@see CLOSE_OPTION}) and closed by an action
     * of their own ({@see CLOSE_HOOK}). Any other request closes them once
     * what it printed is sent ({@see close_at_end()}).
     *
     * @param  WC_Order|null  $order  as the caller has it
     */
    public static function close_later($order_id, $order = null)
    {
        $order_id = (int) $order_id;
        $gateway = orboni_wc_gateway();
        // Not while no key is saved, nor for another gateway's order: nothing of Orboni's to close.
        if ($order_id <= 0 || ! $gateway || (string) $gateway->get_option('secret_key') === '') {
            return;
        }
        $order = $order instanceof WC_Order ? $order : wc_get_order($order_id);
        if (! $order instanceof WC_Order || self::sessions($order) === [] || isset(self::$later[$order_id]) || isset(self::$queued[$order_id])) {
            return;
        }
        if (self::$answering) {
            self::$queued[$order_id] = true;
            if (self::keep_close($order_id)) {
                self::queue_close($order_id);
            }

            return;
        }
        if (! self::$hooked) {
            self::$hooked = true;
            // After WordPress has sent what the request printed (at 1).
            add_action('shutdown', [self::class, 'close_at_end'], 1000);
        }
        self::$later[$order_id] = true;
    }

    /** This request is a webhook's: what it would close is kept and closed apart from it ({@see close_later()}). */
    public static function answering()
    {
        self::$answering = true;
    }

    /**
     * The request ends, its answer sent (where PHP's server lets the
     * connection go before the script ends): the paid orders' other pages,
     * each order under its lock. When another request holds one, a row of
     * its own is kept ({@see CLOSE_OPTION}), and the next read-back closes
     * them.
     */
    public static function close_at_end()
    {
        $todo = array_keys(self::$later);
        self::$later = [];
        if ($todo === []) {
            return;
        }
        self::let_go();
        foreach ($todo as $order_id) {
            $lock = 'orboni_wc_lock_'.$order_id;
            if (! Orboni_WC_Lock::take($lock)) {
                if (self::keep_close($order_id)) {
                    try {
                        self::add_check($order_id, time() + self::CHECK_AGAIN * MINUTE_IN_SECONDS);
                        Orboni_WC_Log::info(sprintf('Order %d: busy, so its other pages are closed by the next check.', $order_id));
                    } catch (Throwable $e) {
                        Orboni_WC_Log::error(sprintf('Order %d: its pages to close are kept, but no check could be scheduled for them: %s', $order_id, $e->getMessage()));
                    }
                }

                continue;
            }
            try {
                self::close_what($order_id);
            } catch (Throwable $e) {
                Orboni_WC_Log::error(sprintf('Order %d: its other pages were not closed: %s', $order_id, $e->getMessage()));
            } finally {
                Orboni_WC_Lock::release($lock);
            }
        }
    }

    /**
     * The answer sent and the connection let go before anything is asked of
     * Orboni, where PHP's server can (WooCommerce's own way, in its
     * `close_http_connection()`): the session written, the request kept
     * running after the browser leaves, then the server told the answer is
     * complete, or what is printed pushed out.
     */
    private static function let_go()
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        ignore_user_abort(true);
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        } else {
            flush();
        }
    }

    /**
     * A row of its own, so a read-back or the action closes the order's
     * pages: a token of its own, so rows are deleted by their name, one at a
     * time.
     *
     * @return bool whether it was kept
     */
    private static function keep_close($order_id)
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a row of its own, past any cache, as the order's lock is.
        $kept = $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::CLOSE_OPTION.(int) $order_id.'_'.wp_generate_password(12, false), (string) time()));
        if (! $kept) {
            Orboni_WC_Log::error(sprintf('Order %d: its other pages to close could not be kept (%s), so they are left open until they run out.', $order_id, (string) $wpdb->last_error));

            return false;
        }

        return true;
    }

    /**
     * The action that closes what a webhook's request kept, run apart from
     * it a minute on, once that request has let the order's lock go (the
     * action would find the lock held, and leave the close to a read-back);
     * the next read-back does it otherwise. One still to run is enough: one
     * running now may have read the rows before this one was kept.
     */
    private static function queue_close($order_id)
    {
        $args = ['order_id' => (int) $order_id];
        $refused = '';
        try {
            $waiting = as_get_scheduled_actions([
                'hook' => self::CLOSE_HOOK, 'args' => $args, 'group' => self::CHECK_GROUP, 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 1,
            ], 'ids');
            if (! $waiting && ! as_schedule_single_action(time() + self::CLOSE_DELAY, self::CLOSE_HOOK, $args, self::CHECK_GROUP)) {
                $refused = 'Action Scheduler did not take it';
            }
        } catch (Throwable $e) {
            $refused = $e->getMessage();
        }
        if ($refused !== '') {
            Orboni_WC_Log::error(sprintf('Order %d: the close of its other pages could not be queued, so the next check does it: %s', $order_id, $refused));
            self::check_again($order_id);
        }
    }

    /** Action Scheduler's: the pages a webhook's request kept to close. */
    public static function close_queued($order_id)
    {
        $gateway = orboni_wc_gateway();
        if ($gateway && (string) $gateway->get_option('secret_key') !== '') {
            self::close_kept((int) $order_id);
        }
    }

    /** @return list<string> the rows a busy request kept to close the order's pages */
    public static function kept($order_id)
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- see close_at_end().
        return array_values(array_map('strval', (array) $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id", $wpdb->esc_like(self::CLOSE_OPTION.(int) $order_id.'_').'%'))));
    }

    /**
     * The pages a busy request kept to close, closed now, under the order's
     * lock, the order paid or not. Only the rows read before the close are
     * deleted, once it is done: one another request adds meanwhile stays for
     * the next read-back, and so do they all when the close fails.
     */
    private static function close_kept($order_id)
    {
        global $wpdb;

        if (self::kept($order_id) === []) {
            return;
        }
        $lock = 'orboni_wc_lock_'.$order_id;
        if (! Orboni_WC_Lock::take($lock)) {
            self::check_again($order_id);

            return;
        }
        $failed = false;
        try {
            $rows = self::kept($order_id);
            if ($rows !== []) {
                self::close_what($order_id);
                foreach ($rows as $name) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- see close_at_end().
                    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s", $name));
                }
            }
        } catch (Throwable $e) {
            $failed = true;
            Orboni_WC_Log::error(sprintf('Order %d: pages kept to close were not closed, so they stay kept: %s', $order_id, $e->getMessage()));
        } finally {
            Orboni_WC_Lock::release($lock);
        }
        if ($failed) {
            self::check_again($order_id);
        }
    }

    /**
     * Each page of a paid order but the one that paid it, that nobody may be
     * paying as Orboni shows it now, closed. A page last applied as paid or
     * run out is final at Orboni, and not asked about. Asked once each, with
     * a short wait, as when an order is cancelled.
     *
     * @throws RuntimeException when the order could not be read
     */
    private static function close_what($order_id)
    {
        $gateway = orboni_wc_gateway();
        $secret = $gateway ? (string) $gateway->get_option('secret_key') : '';
        $order = $secret !== '' ? self::fresh($order_id) : null;
        if (! $order) {
            return;
        }
        $paid_by = self::paid_by($order);
        $states = self::states($order);
        $api = new Orboni_WC_Api($secret, true);
        foreach (array_slice(self::sessions($order), -self::PAGES_READ) as $id) {
            $was = explode(':', (string) ($states[$id] ?? ''))[0];
            if ($id === $paid_by || $was === 'complete' || $was === 'expired') {
                continue;
            }
            $session = $api->get_session($id);
            if (is_wp_error($session)) {
                if (! Orboni_WC_Api::not_found($session)) {
                    Orboni_WC_Log::error(sprintf('Order %d: session %s could not be read to close it: %s', $order_id, $id, $session->get_error_message()));
                    $order->add_order_note(sprintf(
                        /* translators: %s: Orboni checkout session id */
                        __('This order is paid, but its Orboni payment page %s could not be read, so it was not closed. Check it in the Orboni dashboard, and close it there unless a payment is on its way on it.', 'orboni-for-woocommerce'),
                        $id
                    ));
                }

                continue;
            }
            if (! self::untouched($order, $session)) {
                continue;
            }
            $closed = $api->expire_session($id);
            if (is_wp_error($closed)) {
                if (! Orboni_WC_Api::not_found($closed)) {
                    Orboni_WC_Log::error(sprintf('Order %d: session %s could not be closed: %s', $order_id, $id, $closed->get_error_message()));
                    $order->add_order_note(sprintf(
                        /* translators: %s: Orboni checkout session id */
                        __('This order is paid, but its Orboni payment page %s could not be closed. Close it in the Orboni dashboard unless a payment is on its way on it.', 'orboni-for-woocommerce'),
                        $id
                    ));
                }

                continue;
            }
            // Orboni answers a page it would not close as it is: only closed_at says it was.
            if (! empty($closed['closed_at'])) {
                Orboni_WC_Log::info(sprintf('Order %d: paid, so session %s was closed.', $order_id, $id));
                $order->add_order_note(sprintf(
                    /* translators: %s: Orboni checkout session id */
                    __('This order is paid, so its Orboni payment page %s, where nothing was paid and no coin was chosen, was closed: it can no longer be paid as well.', 'orboni-for-woocommerce'),
                    $id
                ));
            }
        }
    }

    /**
     * A paid order moved by someone else to a status that waits for a
     * payment, or cancelled: an order screen opened before the payment and
     * saved after it sets back the status it showed, and only that save is
     * said to be one; another change (another plugin, an update on purpose)
     * is said to be one. Nothing is changed back: a note says so, and the
     * site's admin gets one email. Not Refunded or the trash, which nobody
     * sets by mistake, and not this plugin's own change after money left the
     * chain, made while its step says so.
     *
     * @param  int  $order_id
     * @param  string  $from
     * @param  string  $to
     * @param  WC_Order|null  $order
     */
    public static function set_back($order_id, $from, $to, $order = null)
    {
        $order_id = (int) $order_id;
        $from = (string) $from;
        $to = (string) $to;
        if (! in_array($to, ['pending', 'on-hold', 'failed', 'cancelled'], true) || in_array($from, self::NOT_PAID, true) || isset(self::$set_back[$order_id.':'.$to])) {
            return;
        }
        try {
            $order = self::fresh($order_id);
            $paid_by = $order ? self::paid_by($order) : '';
            if ($paid_by === '' || self::progress($order)['step'] !== self::PAID) {
                return;
            }
            self::$set_back[$order_id.':'.$to] = true;
            // WooCommerce's order screen, saved. Where orders have their own tables, inside its save; where they are
            // posts, WordPress's own save of post.php sets it first. It posts the status it was opened with: another
            // one than the order had means it was opened before the payment, and sets back what it showed.
            $screen = doing_action('woocommerce_process_shop_order_meta') || (is_admin() && did_action('load-post.php'));
            $shown = $screen ? self::shown_status() : '';
            if ($screen && $shown !== '' && $shown !== $from) {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the order's new status, e.g. "Pending payment", 3: the status it had, e.g. "Processing", 4: the status its screen showed, e.g. "Pending payment" */
                    __('This order was paid with crypto (Orboni payment page %1$s), and its status has just been changed to %2$s by its screen, which was opened while the order was %4$s, before the payment, and saved after it. If that was not meant, set it back to %3$s, with Orboni as its payment method and %1$s as its transaction ID: that screen saves those as it showed them too.', 'orboni-for-woocommerce'),
                    $paid_by,
                    wc_get_order_status_name($to),
                    wc_get_order_status_name($from),
                    wc_get_order_status_name($shown)
                );
            } elseif ($screen) {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the order's new status, e.g. "On hold" */
                    __('This order was paid with crypto (Orboni payment page %1$s), and its status has just been changed to %2$s on its screen.', 'orboni-for-woocommerce'),
                    $paid_by,
                    wc_get_order_status_name($to)
                );
            } else {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the order's new status, e.g. "Pending payment", 3: the status it had, e.g. "Processing" */
                    __('This order was paid with crypto (Orboni payment page %1$s), and its status has just been changed to %2$s by another change than its screen (another plugin, or a change made on purpose). Check that it should not be %3$s.', 'orboni-for-woocommerce'),
                    $paid_by,
                    wc_get_order_status_name($to),
                    wc_get_order_status_name($from)
                );
            }
            $order->add_order_note($text);
            self::alert($order, 'set_back:'.$paid_by.':'.$to, $text);
        } catch (Throwable $e) {
            // A listener of WooCommerce's: the change itself goes on.
            Orboni_WC_Log::error(sprintf('Order %d: set to %s after it was paid, but that could not be noted: %s', $order_id, $to, $e->getMessage()));
        }
    }

    /**
     * The status the order's screen was opened with, as it posts it:
     * WooCommerce's own field where orders have their own tables, WordPress's
     * where they are posts. Without `wc-`; an empty string when it posts none.
     */
    private static function shown_status()
    {
        $shown = '';
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- read inside the order screen's own save, which checked its nonce first.
        if (isset($_POST['original_order_status']) && is_string($_POST['original_order_status'])) {
            $shown = sanitize_key(wp_unslash($_POST['original_order_status']));
        } elseif (isset($_POST['original_post_status']) && is_string($_POST['original_post_status'])) {
            $shown = sanitize_key(wp_unslash($_POST['original_post_status']));
        }
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        return (string) preg_replace('/^wc-/', '', $shown);
    }

    /**
     * An order's post status changed, where orders are posts: WordPress's
     * own save of the order screen writes the status the screen was opened
     * with before WooCommerce's save, which then sees no change to tell.
     *
     * @param  string  $new
     * @param  string  $old
     * @param  WP_Post  $post
     */
    public static function post_status($new, $old, $post)
    {
        if (! $post instanceof WP_Post || $new === $old || $post->post_type !== 'shop_order' || OrderUtil::custom_orders_table_usage_is_enabled()) {
            return;
        }
        self::set_back((int) $post->ID, (string) preg_replace('/^wc-/', '', (string) $old), (string) preg_replace('/^wc-/', '', (string) $new));
        self::taken_up((int) $post->ID, (string) preg_replace('/^wc-/', '', (string) $old), (string) preg_replace('/^wc-/', '', (string) $new));
    }

    /**
     * Out of Cancelled (paid on such a page, or taken up again by hand): the
     * pages that cancel left open for their coin are no longer its to close
     * ({@see close_spared()}). Cancelled again later, as one whose page ran
     * out, it keeps its page for a late payment, as any such order does.
     */
    public static function taken_up($order_id, $from, $to)
    {
        if ((string) $from !== 'cancelled' || (string) $to === 'cancelled') {
            return;
        }
        try {
            $order = self::fresh((int) $order_id);
            if ($order && $order->get_meta(self::META_CANCEL_SPARED)) {
                self::save((int) $order_id, [self::META_CANCEL_SPARED => []]);
            }
        } catch (Throwable $e) {
            // A listener of WooCommerce's: the change itself goes on, and close_spared() checks the status again.
            Orboni_WC_Log::error(sprintf('Order %d: the pages its cancel left open could not be let go: %s', (int) $order_id, $e->getMessage()));
        }
    }

    /**
     * An email to the site's admin address, once an order and reason: what
     * needs their attention, and the order's screen.
     *
     * @return bool whether it was sent now
     */
    private static function alert(WC_Order $order, $reason, $text)
    {
        $order_id = $order->get_id();
        $fresh = self::fresh($order_id);
        $alerted = $fresh ? $fresh->get_meta(self::META_ALERTED) : [];
        $alerted = is_array($alerted) ? array_values(array_filter($alerted, 'is_string')) : [];
        if (in_array($reason, $alerted, true)) {
            return false;
        }
        $alerted[] = $reason;
        self::save($order_id, [self::META_ALERTED => $alerted]);

        try {
            $sent = wp_mail((string) get_option('admin_email'), sprintf(
                /* translators: 1: store name, 2: order number */
                __('[%1$s] A crypto payment needs your attention: order %2$s', 'orboni-for-woocommerce'),
                wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES),
                $order->get_order_number()
            ), $text."\n\n".sprintf(
                /* translators: %s: the order's screen in the admin */
                __('The order: %s', 'orboni-for-woocommerce'),
                $order->get_edit_order_url()
            )."\n");
        } catch (Throwable $e) {
            // Another plugin's mailer: the note says it all the same.
            Orboni_WC_Log::error(sprintf('Order %d: the email to the site\'s admin failed: %s', $order_id, $e->getMessage()));

            return false;
        }
        if (! $sent) {
            // The site's mailer refused it: logged, and not tried again (the note says it all the same).
            Orboni_WC_Log::error(sprintf('Order %d: the email to the site\'s admin could not be sent (%s).', $order_id, $reason));

            return false;
        }
        Orboni_WC_Log::info(sprintf('Order %d: the site\'s admin was emailed (%s).', $order_id, $reason));

        return true;
    }

    /**
     * WooCommerce cancels an order unpaid after "Hold stock" minutes (60 by
     * default). An Orboni order waits instead while its payment page is open
     * and an hour past it (KEEP_UNPAID_AFTER_EXPIRY): what was sent in time
     * may still confirm, and a check after the page's end cancels it if
     * nothing came. So does an order whose payment is here and could not be
     * recorded yet, and one a coin chosen on one of its pages holds, until
     * an hour past that page's end ({@see coin_held()}; later for a page
     * Orboni holds open past its time). Its stock is not held past those:
     * once WooCommerce cancels it, {@see cancelled()} closes its pages, and
     * money that arrives late is held for the merchant's review.
     */
    public static function keep_unpaid($cancel, $order)
    {
        if (! $order instanceof WC_Order) {
            return $cancel;
        }
        // Paid, or its payment being recorded. Paid and then set back to pending (a stale order screen) is still paid.
        // A coin chosen on one of its pages, within its hour: the buyer may have sent from an exchange.
        if (self::unfinished($order) || self::progress($order)['step'] === self::PAID || self::coin_held($order) !== '') {
            return false;
        }
        $expires = $order->get_payment_method() === 'orboni' ? (int) $order->get_meta(self::META_EXPIRES) : 0;

        return $expires > 0 && time() < $expires + self::KEEP_UNPAID_AFTER_EXPIRY * MINUTE_IN_SECONDS ? false : $cancel;
    }

    /**
     * An order turned Cancelled (by an admin, WooCommerce's own time limit,
     * the buyer or another plugin): its pages are closed ({@see
     * close_pages()}). Not when this plugin cancels it because its page ran
     * out with nothing paid: Orboni then completes a payment that arrives
     * late, and the order follows it.
     *
     * @param  int  $order_id
     * @param  WC_Order|null  $order
     */
    public static function cancelled($order_id, $order = null)
    {
        $order_id = (int) $order_id;
        if ($order_id === self::$running_out) {
            return;
        }
        $order = $order instanceof WC_Order ? $order : wc_get_order($order_id);
        if ($order instanceof WC_Order) {
            // The store's own cancel (its screens, its list, its API): as it is. The buyer's, WooCommerce's time
            // limit's or another plugin's spares a page a coin was chosen on for a while ({@see coin_waits()}).
            self::close_pages($order, 'cancelled', true, self::by_store());
        }
    }

    /**
     * Put in the trash the way WooCommerce does it, once it is.
     *
     * @param  int  $order_id
     */
    public static function trashed($order_id)
    {
        $order = wc_get_order((int) $order_id);
        if ($order instanceof WC_Order) {
            self::close_pages($order, 'in the trash', true);
        }
    }

    /**
     * Put in the trash from WordPress's own list, where orders are posts.
     *
     * @param  int  $post_id
     */
    public static function trashed_post($post_id)
    {
        $order = self::post_order($post_id);
        if ($order) {
            self::close_pages($order, 'in the trash', true);
        }
    }

    /**
     * About to be deleted for good, the way WooCommerce does it: its pages
     * are closed while its meta is still there. Only logged: the order, and
     * its notes, are going.
     *
     * @param  int  $order_id
     * @param  WC_Order|null  $order
     */
    public static function deleting($order_id, $order = null)
    {
        $order = $order instanceof WC_Order ? $order : wc_get_order((int) $order_id);
        if ($order instanceof WC_Order) {
            self::close_pages($order, 'deleted', false);
        }
    }

    /**
     * About to be deleted for good from WordPress's own list, where orders
     * are posts.
     *
     * @param  int  $post_id
     */
    public static function deleting_post($post_id)
    {
        $order = self::post_order($post_id);
        if ($order) {
            self::close_pages($order, 'deleted', false);
        }
    }

    /**
     * The order a post is, where orders are kept as posts. Where they have
     * their own tables, a post is at most a copy: WooCommerce's own hooks
     * tell of those orders.
     *
     * @return WC_Order|null
     */
    private static function post_order($post_id)
    {
        if (get_post_type((int) $post_id) !== 'shop_order' || OrderUtil::custom_orders_table_usage_is_enabled()) {
            return null;
        }
        $order = wc_get_order((int) $post_id);

        return $order instanceof WC_Order ? $order : null;
    }

    /**
     * The pages of an order that no longer waits for them (cancelled, in the
     * trash, deleted for good), closed at Orboni while they may still be
     * paid. That is while one is open, and for a day after it expired:
     * Orboni completes a payment that arrives that late, which would pay the
     * order. Closed, what arrives is held for the merchant's review in the
     * Orboni dashboard. A page paid meanwhile stays paid: the webhook or a
     * check says so on the order.
     *
     * A payment already on a page is never turned into one held for review:
     * on its way, part paid while the page is open, or paid and not recorded
     * here yet, the page is left as it is, and a note says so. So is a
     * payment held already (it has its note). WooCommerce tells its
     * listeners after the change, so this is all that can be done for it.
     *
     * It is asked inside the request that cancels, trashes or deletes: each
     * page is asked once, with a short wait, and once Orboni is not reached
     * no other page of this request is asked (a page that cannot be read is
     * never closed unread; a note says to check it). A page this site last
     * saw paid, or run out, of an order whose newest page ended more than
     * LATE_HOURS ago, is not asked about: a bulk action on old orders sends
     * nothing to Orboni.
     *
     * A cancel that is not the store's own (the buyer's, WooCommerce's time
     * limit, another plugin's work) leaves a page with a coin chosen on it
     * open while it is open and for an hour after its end: the buyer may
     * have sent the payment from an exchange. A note says so.
     *
     * @param  string  $why  for the log: "cancelled", "in the trash" or "deleted"
     * @param  bool  $noted  whether the order takes notes: not while it is deleted
     * @param  bool  $by_store  whether someone who manages the store's orders did it
     */
    private static function close_pages(WC_Order $order, $why, $noted, $by_store = true)
    {
        $order_id = $order->get_id();
        $gateway = orboni_wc_gateway();
        $secret = $gateway ? (string) $gateway->get_option('secret_key') : '';
        if ($secret === '' || isset(self::$closing[$order_id])) {
            return;
        }
        self::$closing[$order_id] = true;

        $api = new Orboni_WC_Api($secret, true);
        $states = self::states($order);
        $ended = (int) $order->get_meta(self::META_EXPIRES) < time() - self::LATE_HOURS * HOUR_IN_SECONDS;
        $spared = [];
        foreach (array_slice(self::sessions($order), -self::PAGES_READ) as $id) {
            $seen = (string) ($states[$id] ?? '');
            $was = explode(':', $seen)[0];
            if ($was === 'complete' || ($ended && $was !== '' && $was !== 'open')) {
                continue;
            }
            try {
                $session = $api->get_session($id);
                if (is_wp_error($session)) {
                    // Orboni has no such page: nothing can be paid on it. Otherwise it is not closed
                    // unread, as it may have money on its way; nothing asks again.
                    if (! Orboni_WC_Api::not_found($session)) {
                        Orboni_WC_Log::error(sprintf('Order %d: %s, but session %s could not be read, so it was not closed: %s', $order_id, $why, $id, $session->get_error_message()));
                        if ($noted) {
                            $order->add_order_note(sprintf(
                                /* translators: %s: Orboni checkout session id */
                                __('This order no longer waits for its payment, but its Orboni payment page %s could not be read, so it was not closed. Check it in the Orboni dashboard, and close it there unless a payment is on its way on it, so that money sent to it later is held for your review.', 'orboni-for-woocommerce'),
                                $id
                            ));
                        }
                    }

                    continue;
                }
                if (! self::belongs($order, $session)) {
                    // Another store's or another order's, such as a copy of this store's database: never closed from here.
                    Orboni_WC_Log::error(sprintf('Order %d: %s, but session %s is not this order\'s, so it was not closed.', $order_id, $why, $id));

                    continue;
                }
                if (self::moving($session, $seen)) {
                    $said = sprintf('Order %d: %s, but money is on its way on session %s; it was not closed.', $order_id, $why, $id);
                    if ($noted) {
                        Orboni_WC_Log::info($said);
                        $order->add_order_note(sprintf(
                            /* translators: %s: Orboni checkout session id */
                            __('This order no longer waits for its payment, but money is on its way on its Orboni payment page %s, so the page was not closed. Check the payment in the Orboni dashboard.', 'orboni-for-woocommerce'),
                            $id
                        ));
                    } else {
                        // No note can say it: always in the log.
                        Orboni_WC_Log::error($said);
                    }

                    continue;
                }
                if (! self::payable($session)) {
                    continue;
                }
                if (! $by_store && self::coin_waits($session)) {
                    Orboni_WC_Log::info(sprintf('Order %d: %s, but a coin is chosen on session %s; it is closed an hour after its end.', $order_id, $why, $id));
                    $spared[$id] = self::spare_end($session);
                    if ($noted) {
                        $order->add_order_note(sprintf(
                            /* translators: %s: Orboni checkout session id */
                            __('This order was cancelled, but a coin was chosen on its Orboni payment page %s, so the page was left open for now: the buyer may have sent the payment from an exchange, and a payment that arrives on it still pays this order. An hour after the page\'s end it is closed, unless money is on its way on it.', 'orboni-for-woocommerce'),
                            $id
                        ));
                    }

                    continue;
                }

                $closed = $api->expire_session($id);
                if (is_wp_error($closed)) {
                    if (! Orboni_WC_Api::not_found($closed)) {
                        Orboni_WC_Log::error(sprintf('Order %d: %s, but session %s could not be closed: %s', $order_id, $why, $id, $closed->get_error_message()));
                        if ($noted) {
                            $order->add_order_note(sprintf(
                                /* translators: %s: Orboni checkout session id */
                                __('This order no longer waits for its payment, but its Orboni payment page %s could not be closed. Close it in the Orboni dashboard, so that money sent to it is held for your review.', 'orboni-for-woocommerce'),
                                $id
                            ));
                        }
                    }

                    continue;
                }
                // Orboni answers a page it would not close as it is: only closed_at says it was.
                if (! empty($closed['closed_at'])) {
                    Orboni_WC_Log::info(sprintf('Order %d: %s, so session %s was closed.', $order_id, $why, $id));
                    if ($noted) {
                        $order->add_order_note(sprintf(
                            /* translators: %s: Orboni checkout session id */
                            __('This order no longer waits for its payment: its Orboni payment page %s is closed, and money sent to it from now on is held for your review in the Orboni dashboard.', 'orboni-for-woocommerce'),
                            $id
                        ));
                    }
                }
            } catch (Throwable $e) {
                // A listener of WooCommerce's: the change itself goes on.
                Orboni_WC_Log::error(sprintf('Order %d: %s, but session %s was not closed: %s', $order_id, $why, $id, $e->getMessage()));
            }
        }
        if ($spared !== []) {
            try {
                // Kept with their end: a read-back looks at each when it should have run out, and closes it an hour after.
                $fresh = self::fresh($order_id);
                $kept = $fresh ? $fresh->get_meta(self::META_CANCEL_SPARED) : [];
                self::save($order_id, [self::META_CANCEL_SPARED => $spared + (is_array($kept) ? $kept : [])]);
                self::add_check($order_id, min(array_map([self::class, 'spare_look'], $spared)));
            } catch (Throwable $e) {
                Orboni_WC_Log::error(sprintf('Order %d: the pages left open for their coin could not be kept to close later: %s', $order_id, $e->getMessage()));
            }
        }
    }

    /**
     * The pages a cancel that was not the store's own left open for the coin
     * chosen on them ({@see close_pages()}), each with its end. A read-back
     * that finds a page past that end reads it, under the order's lock, while
     * the order is still cancelled. Still open, held by Orboni past its time
     * (a network it cannot read), it is looked at again a quarter of an hour
     * later, and its end is kept as that look ({@see spare_end()}): when that
     * look finds it run out, it ran out before then. Run out, it waits until
     * an hour after the later of that end and Orboni's, then it is closed
     * while it is this order's, nothing is paid or on its way on it, and
     * Orboni could still complete a payment on it ({@see payable()}). Money on
     * it (which puts the order on hold first) leaves it open, as a cancel
     * does. One Orboni could not be read about, or would not close, is tried
     * again a quarter of an hour later. Past LATE_HOURS after its end it is
     * let go: Orboni completes nothing on it any more.
     */
    private static function close_spared($order_id)
    {
        $gateway = orboni_wc_gateway();
        $secret = $gateway ? (string) $gateway->get_option('secret_key') : '';
        if ($secret === '') {
            return;
        }
        try {
            $order = self::fresh($order_id);
            $spared = $order ? $order->get_meta(self::META_CANCEL_SPARED) : [];
        } catch (Throwable $e) {
            Orboni_WC_Log::error(sprintf('Order %d: the pages left open for their coin could not be read: %s', $order_id, $e->getMessage()));
            self::check_again($order_id);

            return;
        }
        if (! is_array($spared) || $spared === []) {
            return;
        }
        $lock = 'orboni_wc_lock_'.$order_id;
        if (! Orboni_WC_Lock::take($lock)) {
            self::check_again($order_id);

            return;
        }
        try {
            $order = self::fresh($order_id);
            $spared = $order ? $order->get_meta(self::META_CANCEL_SPARED) : [];
            if (! $order || ! is_array($spared)) {
                return;
            }
            $left = [];
            $retry = false;
            $api = new Orboni_WC_Api($secret, true);
            foreach ($spared as $id => $ends) {
                $id = (string) $id;
                $ends = (int) $ends;
                if (! $order->has_status('cancelled') || $ends < time() - self::LATE_HOURS * HOUR_IN_SECONDS) {
                    continue;
                }
                if ($ends > time()) {
                    // Not run out yet, as far as anyone knows: nothing to look at.
                    $left[$id] = $ends;

                    continue;
                }
                $session = $api->get_session($id);
                if (is_wp_error($session)) {
                    if (! Orboni_WC_Api::not_found($session)) {
                        Orboni_WC_Log::error(sprintf('Order %d: session %s, left open for its coin, could not be read to close it: %s', $order_id, $id, $session->get_error_message()));
                        $left[$id] = $ends;
                        $retry = true;
                    }

                    continue;
                }
                if (! self::belongs($order, $session)) {
                    continue;
                }
                if (($session['status'] ?? '') === 'open') {
                    $left[$id] = max($ends, self::spare_end($session));

                    continue;
                }
                // The later of its end as kept (it was seen open until then) and Orboni's.
                $ends = max($ends, (int) ($session['expires_at'] ?? 0));
                if ($ends + self::COIN_SECONDS > time()) {
                    $left[$id] = $ends;

                    continue;
                }
                if ((string) ($session['payment_status'] ?? '') !== 'unpaid' || ! self::payable($session)) {
                    continue;
                }
                $closed = $api->expire_session($id);
                if (is_wp_error($closed)) {
                    if (! Orboni_WC_Api::not_found($closed)) {
                        Orboni_WC_Log::error(sprintf('Order %d: session %s, left open for its coin, could not be closed: %s', $order_id, $id, $closed->get_error_message()));
                        $left[$id] = $ends;
                        $retry = true;
                    }

                    continue;
                }
                // Orboni answers a page it would not close as it is: only closed_at says it was.
                if (! empty($closed['closed_at'])) {
                    Orboni_WC_Log::info(sprintf('Order %d: session %s, left open for its coin, closed an hour after its end.', $order_id, $id));
                    $order->add_order_note(sprintf(
                        /* translators: %s: Orboni checkout session id */
                        __('Its Orboni payment page %s, left open for the coin chosen on it when this order was cancelled, is closed now, an hour after its end: money sent to it from now on is held for your review in the Orboni dashboard.', 'orboni-for-woocommerce'),
                        $id
                    ));
                }
            }
            // A page another cancel kept meanwhile, without the lock ({@see close_pages()}), stays; one let go
            // meanwhile (the order taken up again, {@see taken_up()}) is not kept again.
            $fresh = self::fresh($order_id);
            $now = $fresh ? $fresh->get_meta(self::META_CANCEL_SPARED) : [];
            $now = is_array($now) ? $now : [];
            $left = array_intersect_key($left, $now) + array_diff_key($now, $spared);
            if ($left !== $now) {
                self::save($order_id, [self::META_CANCEL_SPARED => $left]);
            }
            if ($left !== []) {
                $next = min(array_map([self::class, 'spare_look'], $left));
                // Never sooner than CHECK_AGAIN minutes after a read or close that failed, nor in a loop.
                self::add_check($order_id, max($next, time() + ($retry ? self::CHECK_AGAIN * MINUTE_IN_SECONDS : MINUTE_IN_SECONDS)));
            }
        } catch (Throwable $e) {
            Orboni_WC_Log::error(sprintf('Order %d: the pages left open for their coin were not closed: %s', $order_id, $e->getMessage()));
            self::check_again($order_id);
        } finally {
            Orboni_WC_Lock::release($lock);
        }
    }

    /**
     * A page with a coin chosen, left open by a cancel: when it ends, as kept.
     * Orboni's end while it is open before it; one Orboni still shows open
     * past its time (a network it cannot read) is open at least until it is
     * looked at again, CHECK_AGAIN minutes on, so the hour after it counts
     * from no sooner than it ran out.
     *
     * @param  array<string, mixed>  $session
     */
    private static function spare_end(array $session)
    {
        $ends = (int) ($session['expires_at'] ?? 0);

        return ($session['status'] ?? '') === 'open' && $ends <= time() ? time() + self::CHECK_AGAIN * MINUTE_IN_SECONDS : $ends;
    }

    /** When a page a cancel left open is to be looked at: at its end while that is ahead, an hour after it once it is past. */
    private static function spare_look($ends)
    {
        return (int) $ends > time() ? (int) $ends : (int) $ends + self::COIN_SECONDS;
    }

    /**
     * A page of this order read with a coin chosen on it, that Orboni could
     * still complete a payment on, is kept with its end: Orboni's, or
     * CHECK_AGAIN minutes on for one it still shows open past its time, and
     * never earlier than the end it had kept (a page held open, then ended
     * by Orboni, whose own end stays where it was, keeps the later one). One
     * read paid, closed or held for review is dropped.
     *
     * @param  array<string, mixed>  $session  as just read, this order's
     */
    private static function coin_seen($order_id, array $session)
    {
        $id = (string) ($session['id'] ?? '');
        $order = self::fresh($order_id);
        $coins = $order ? $order->get_meta(self::META_COINS) : [];
        $coins = is_array($coins) ? $coins : [];
        $keep = ! empty($session['payment']) && self::payable($session);
        if (! $order || $id === '' || (! $keep && ! isset($coins[$id]))) {
            return;
        }
        if ($keep) {
            $ends = max(self::spare_end($session), (int) ($coins[$id] ?? 0));
            if (($coins[$id] ?? null) === $ends) {
                return;
            }
            $coins[$id] = $ends;
        } else {
            unset($coins[$id]);
        }
        self::save($order_id, [self::META_COINS => array_slice($coins, -self::PAGES_READ, null, true)]);
    }

    /** The page whose coin, chosen within its hour (COIN_SECONDS after its end), holds the order; an empty string when none does. */
    private static function coin_held(WC_Order $order)
    {
        $coins = $order->get_meta(self::META_COINS);
        $pages = array_slice(self::sessions($order), -self::PAGES_READ);
        foreach (is_array($coins) ? $coins : [] as $id => $ends) {
            if ((int) $ends + self::COIN_SECONDS > time() && in_array((string) $id, $pages, true)) {
                return (string) $id;
            }
        }

        return '';
    }

    /**
     * What keeps an order whose current page ran out unpaid from being
     * cancelled now: a coin chosen on that page or another of its newest
     * ten, open or ended less than an hour ago (the buyer may have sent the
     * payment from an exchange, and Orboni completes it on that page); or,
     * while the order's newest page ended less than LATE_HOURS ago, another
     * page last seen open, or never read, that this request has not read
     * (it may have a coin chosen on it since).
     *
     * @param  string  $id  the page that ran out
     * @return array{0: string, 1: int}|null the page that holds it, and when its hour ends (0 for one not read yet)
     */
    private static function holder(WC_Order $order, $id)
    {
        $coin = self::coin_held($order);
        if ($coin !== '') {
            $coins = (array) $order->get_meta(self::META_COINS);

            return [$coin, (int) $coins[$coin] + self::COIN_SECONDS];
        }
        if ((int) $order->get_meta(self::META_EXPIRES) <= time() - self::LATE_HOURS * HOUR_IN_SECONDS) {
            return null;
        }
        $states = self::states($order);
        foreach (array_slice(self::sessions($order), -self::PAGES_READ) as $page) {
            $state = (string) ($states[$page] ?? '');
            if ($page !== $id && ($state === '' || strpos($state, 'open:') === 0) && ! isset(self::$read_now[$page])) {
                return [$page, 0];
            }
        }

        return null;
    }

    /**
     * The order's current page ran out unpaid while something holds the
     * order ({@see holder()}): it stays as it is, and a read-back looks
     * again, an hour after that page's end, or in a minute for a page this
     * request did not read (one it could not read has its read-back set
     * already). Said once a page.
     *
     * @param  string  $id  the page that ran out
     * @param  array{0: string, 1: int}  $held
     *
     * @throws RuntimeException when the order could not be read
     */
    private static function wait($order_id, $id, array $held)
    {
        [$page, $until] = $held;
        $order = self::fresh($order_id);
        if (! $order) {
            return;
        }
        $wait = $order->get_meta(self::META_WAIT);
        $said = is_array($wait) && ($wait['page'] ?? '') === $id ? array_values(array_filter((array) ($wait['said'] ?? []), 'is_string')) : [];
        if ($until > 0 && ! in_array($page, $said, true)) {
            $order->add_order_note($page === $id
                ? sprintf(
                    /* translators: %s: Orboni checkout session id */
                    __('The Orboni payment page %s ran out with nothing paid, but a coin was chosen on it, so this order is not cancelled until an hour after its end: the buyer may have sent the payment from an exchange, and a payment that arrives on it still pays this order.', 'orboni-for-woocommerce'),
                    $id
                )
                : sprintf(
                    /* translators: 1: the Orboni checkout session id that ran out, 2: another of the order's session ids */
                    __('The Orboni payment page %1$s ran out with nothing paid, but a coin was chosen on its Orboni payment page %2$s, so this order is not cancelled until an hour after that page\'s end: the buyer may have sent the payment from an exchange, and a payment that arrives on it still pays this order.', 'orboni-for-woocommerce'),
                    $id,
                    $page
                ));
            $said[] = $page;
        }
        self::save($order_id, [self::META_WAIT => ['page' => $id, 'said' => $said]]);
        Orboni_WC_Log::info(sprintf('Order %d: session %s ran out, but session %s holds the order.', $order_id, $id, $page));
        if ($until > 0) {
            self::add_check($order_id, $until + MINUTE_IN_SECONDS);
        } elseif (! isset(self::$unread[$page])) {
            self::add_check($order_id, time() + MINUTE_IN_SECONDS);
        }
    }

    /**
     * A read-back, after the order's pages were read: an order kept for a
     * page that ran out ({@see wait()}) is cancelled once nothing holds it,
     * as one whose page ran out unpaid. Not when it was paid, put on hold,
     * moved on, or given another page meanwhile.
     */
    private static function release_held($order_id)
    {
        try {
            $order = self::fresh($order_id);
            $wait = $order ? $order->get_meta(self::META_WAIT) : '';
        } catch (Throwable $e) {
            Orboni_WC_Log::error(sprintf('Order %d: whether a page still holds it could not be read: %s', $order_id, $e->getMessage()));
            self::check_again($order_id);

            return;
        }
        if (! is_array($wait) || ($wait['page'] ?? '') === '') {
            return;
        }
        $lock = 'orboni_wc_lock_'.$order_id;
        if (! Orboni_WC_Lock::take($lock)) {
            self::check_again($order_id);

            return;
        }
        try {
            $order = self::fresh($order_id);
            $wait = $order ? $order->get_meta(self::META_WAIT) : '';
            $id = is_array($wait) ? (string) ($wait['page'] ?? '') : '';
            if (! $order || $id === '') {
                return;
            }
            // Never while a payment is being recorded, or was (a step WooCommerce refused leaves it pending).
            $still = self::paid_by($order) === '' && ! self::unfinished($order) && self::progress($order)['step'] !== self::PAID
                && $order->get_payment_method('edit') === 'orboni' && $order->has_status('pending')
                && (string) $order->get_meta(Orboni_WC_Gateway::META_SESSION) === $id
                && (self::states($order)[$id] ?? '') === 'expired:unpaid' && ! self::elsewhere($order, $id);
            if ($still && ($held = self::holder($order, $id)) !== null) {
                self::wait($order_id, $id, $held);

                return;
            }
            self::save($order_id, [self::META_WAIT => '']);
            if ($still) {
                self::$running_out = $order_id;
                try {
                    self::set_status($order_id, 'cancelled');
                } finally {
                    self::$running_out = 0;
                }
                $order->add_order_note(__('The Orboni payment page expired with nothing paid.', 'orboni-for-woocommerce'));
            }
        } catch (Throwable $e) {
            Orboni_WC_Log::error(sprintf('Order %d: the order a page held was not let go: %s', $order_id, $e->getMessage()));
            self::check_again($order_id);
        } finally {
            Orboni_WC_Lock::release($lock);
        }
    }

    /** An action of Action Scheduler's begins: {@see by_store()}. */
    public static function in_queue()
    {
        self::$in_queue = true;
    }

    /** An action of Action Scheduler's ended, or failed. */
    public static function out_of_queue()
    {
        self::$in_queue = false;
    }

    /**
     * A cancel the store made itself: by someone who may edit orders, on a
     * request of their own. Never WP-Cron's or Action Scheduler's work (a
     * time limit, another plugin's): their runner may carry the cookies of
     * whoever's visit started it, an admin's too.
     */
    private static function by_store()
    {
        return current_user_can('edit_shop_orders') && ! wp_doing_cron() && ! self::$in_queue;
    }

    /**
     * A page with a coin chosen on it, open or ended less than an hour ago
     * (COIN_SECONDS): an address was shown, and a transfer sent from an
     * exchange may not be seen yet.
     *
     * @param  array<string, mixed>  $session
     */
    private static function coin_waits(array $session)
    {
        return ! empty($session['payment'])
            && (($session['status'] ?? '') === 'open' || (int) ($session['expires_at'] ?? 0) > time() - self::COIN_SECONDS);
    }

    /**
     * A page Orboni may still complete a payment on: open, or expired less
     * than LATE_HOURS ago, not closed and not held for review (Orboni does
     * not close one held: it answers it unchanged).
     *
     * @param  array<string, mixed>  $session
     */
    private static function payable(array $session)
    {
        $status = (string) ($session['status'] ?? '');

        return $status === 'open' || ($status === 'expired' && empty($session['closed_at']) && empty($session['needs_review'])
            && (int) ($session['expires_at'] ?? 0) > time() - self::LATE_HOURS * HOUR_IN_SECONDS);
    }

    /**
     * Money on the page that closing it would turn into a payment held for
     * review: on its way, part paid while the page is open, or paid and not
     * recorded on the order yet.
     *
     * @param  array<string, mixed>  $session
     * @param  string  $seen  the page's state as last applied
     */
    private static function moving(array $session, $seen)
    {
        $status = (string) ($session['status'] ?? '');
        $payment = (string) ($session['payment_status'] ?? '');

        return $payment === 'processing' || ($payment === 'partially_paid' && $status === 'open')
            || (self::state($session) === 'complete:paid' && $seen !== 'complete:paid');
    }

    /** Paid, with a step WooCommerce has not done yet. */
    public static function unfinished(WC_Order $order)
    {
        return in_array(self::progress($order)['step'], [self::PAYING, self::BY_HAND, self::PAYING_AGAIN, self::REVERSING], true);
    }

    /** It waits for a payment, as the buyer's page tells it. */
    public static function takes_payment(WC_Order $order)
    {
        return self::open($order);
    }

    /** It waits for a payment: WooCommerce's payment_complete() would take it on. */
    private static function open(WC_Order $order)
    {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own, as payment_complete() has it.
        return $order->has_status((array) apply_filters('woocommerce_valid_order_statuses_for_payment_complete', ['on-hold', 'pending', 'failed', 'cancelled'], $order));
    }

    /** Paid, or in a status of another plugin's: neither waiting for a payment nor over. */
    private static function moved_on(WC_Order $order)
    {
        return ! self::open($order)
            && ! $order->has_status(['on-hold', 'pending', 'failed', 'cancelled', 'refunded', 'trash', 'draft', 'auto-draft', 'checkout-draft']);
    }

    /** @return array<string, string> by page */
    private static function states(WC_Order $order)
    {
        $kept = $order->get_meta(self::META_STATE);
        if (is_array($kept)) {
            return $kept;
        }
        // Kept before 1.0.1: "id:status:payment_status" of the page read last.
        $parts = explode(':', (string) $kept);

        return count($parts) === 3 ? [$parts[0] => $parts[1].':'.$parts[2]] : [];
    }

    /** @param  array<string, mixed>  $session */
    private static function state(array $session)
    {
        return ($session['status'] ?? '').':'.($session['payment_status'] ?? '');
    }

    /** @param  array<string, mixed>  $session */
    private static function set_state($order_id, array $session)
    {
        $order = self::fresh($order_id);
        if ($order) {
            $states = self::states($order);
            $states[(string) $session['id']] = self::state($session);
            self::save($order_id, [self::META_STATE => $states]);
        }
    }

    /**
     * Whether money arrived, or is on its way, on another of the order's
     * pages: as last applied, or as read in this request (a step that failed
     * after the read, such as the payment's first, keeps no state for it).
     */
    private static function elsewhere(WC_Order $order, $id)
    {
        foreach (self::states($order) as $page => $state) {
            if ($page !== $id && self::has_money(['payment_status' => explode(':', $state)[1] ?? ''])) {
                return true;
            }
        }
        foreach (array_keys(self::$money_read) as $page) {
            if ((string) $page !== $id && in_array((string) $page, self::sessions($order), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{step: string, by: string, before: string} one of the steps above, or an empty string; the session
     *                                                         that paid the order, which one paid before 1.0.1 has only as its
     *                                                         transaction; and the status the order had before the step: the one
     *                                                         to go back to when its money is back
     */
    private static function progress(WC_Order $order)
    {
        $kept = $order->get_meta(self::META_STEP);

        return array_merge(['step' => '', 'by' => '', 'before' => ''], is_array($kept) ? $kept : []);
    }

    /**
     * @param  array<string, string>  $changes  to what {@see progress()} tells
     *
     * @throws RuntimeException when it was not saved
     */
    private static function move_on($order_id, array $changes)
    {
        $order = self::fresh($order_id);
        $progress = $order ? array_merge(self::progress($order), $changes) : [];
        $order = $order ? self::save($order_id, [self::META_STEP => $progress]) : null;
        if (! $order || self::progress($order) !== $progress) {
            throw new RuntimeException('How far the order\'s payment got was not saved.');
        }
    }

    /** The session that paid the order, or an empty string. */
    private static function paid_by(WC_Order $order)
    {
        $id = self::progress($order)['by'];
        if ($id === '') {
            // Before 1.0.1.
            $transaction = (string) $order->get_transaction_id('edit');
            $id = in_array($transaction, self::sessions($order), true) ? $transaction : '';
        }

        return $id;
    }

    /**
     * The order's meta, and nothing else of it.
     *
     * @param  array<string, mixed>  $values
     * @return WC_Order|null the order read back
     */
    private static function save($order_id, array $values)
    {
        $order = self::fresh($order_id);
        if (! $order) {
            return null;
        }
        foreach ($values as $key => $value) {
            $order->update_meta_data($key, $value);
        }
        $order->save_meta_data();

        return self::fresh($order_id);
    }

    /**
     * This order's session: made for it by this store. The webhook checks
     * the same before reading anything back, and a session read back is
     * checked again here. The order's payment method is not: a buyer who
     * went back and chose another may still pay this page.
     *
     * @param  array<string, mixed>  $session
     */
    private static function belongs(WC_Order $order, array $session)
    {
        return in_array((string) ($session['id'] ?? ''), self::sessions($order), true)
            && (string) ($session['client_reference_id'] ?? '') === (string) $order->get_id()
            && Orboni_WC_Gateway::is_site(((array) ($session['metadata'] ?? []))['woocommerce_site'] ?? '');
    }

    /**
     * A page of this order that nobody may be paying, as Orboni shows it
     * now: open, nothing paid, within its time, and no coin chosen on it. A
     * coin chosen means an address was shown, and the buyer may have sent
     * to it from an exchange; Orboni's page chooses the coin by itself when
     * it offers only one.
     *
     * @param  mixed  $session
     */
    public static function untouched(WC_Order $order, $session)
    {
        return is_array($session) && self::belongs($order, $session)
            && ($session['status'] ?? '') === 'open' && ($session['payment_status'] ?? '') === 'unpaid'
            && (int) ($session['expires_at'] ?? 0) > time()
            && array_key_exists('payment', $session) && $session['payment'] === null;
    }

    /**
     * A page of this order, open with nothing paid, with a coin chosen on
     * it: the buyer may be paying it.
     *
     * @param  mixed  $session
     */
    public static function picking(WC_Order $order, $session)
    {
        return is_array($session) && self::belongs($order, $session)
            && ($session['status'] ?? '') === 'open' && ($session['payment_status'] ?? '') === 'unpaid'
            && ! empty($session['payment']);
    }

    /**
     * The back link left this page open for the coin chosen on it: true the
     * first time, so its note is written once however often the buyer
     * comes back by it.
     */
    public static function spare($order_id, $session_id)
    {
        $order = self::fresh($order_id);
        $spared = $order ? $order->get_meta(self::META_SPARED) : [];
        $spared = is_array($spared) ? array_values(array_filter($spared, 'is_string')) : [];
        if (! $order || in_array((string) $session_id, $spared, true)) {
            return false;
        }
        $spared[] = (string) $session_id;
        self::save($order_id, [self::META_SPARED => array_slice($spared, -self::PAGES_READ)]);

        return true;
    }

    /** Whether what `payment_complete()` saves for this session is in the database. */
    private static function granted(WC_Order $order, $id)
    {
        return Orboni_WC_Actions::begun($order->get_id()) || (string) $order->get_transaction_id('edit') === $id;
    }

    /** Orboni says that money which paid it left the chain. @param  array<string, mixed>  $session */
    private static function left_chain(array $session, $event)
    {
        return self::state($session) !== 'complete:paid' && ($event === self::REVERSED || ($session['review_reason'] ?? '') === 'reversed');
    }

    /**
     * @param  array<string, mixed>  $session  Orboni's checkout session object
     * @param  string  $event  the webhook's type, when a webhook brought it
     *
     * @throws RuntimeException when WooCommerce did not do a step
     */
    private static function apply(WC_Order $order, array $session, $event = '')
    {
        $order_id = $order->get_id();
        $id = (string) ($session['id'] ?? '');
        if (! self::belongs($order, $session)) {
            Orboni_WC_Log::error(sprintf('Order %d: session %s is not this order\'s; left alone.', $order_id, $id));

            return;
        }
        self::coin_seen($order_id, $session);

        $paid_by = self::paid_by($order);
        // Its payment came and none of it is recorded yet: what became of the order since is looked at anew.
        $again = $paid_by === $id && self::step($order, $paid_by) === self::PAYING && ! self::granted($order, $id);
        if ($paid_by !== '' && ! $again) {
            self::follow($order, $paid_by, $session, $event);

            return;
        }

        $state = self::state($session);
        if ($state === 'complete:paid') {
            if (($again || (self::states($order)[$id] ?? '') !== $state) && self::arrived($order, $session, $again)) {
                self::set_state($order_id, $session);
            }

            return;
        }

        if ($again) {
            if (! self::left_chain($session, $event)) {
                return;
            }
            self::move_on($order_id, ['step' => '', 'by' => '']);
            self::left_note($order, $session, __('The order had not been marked paid yet.', 'orboni-for-woocommerce'));
        } elseif ((self::states($order)[$id] ?? '') === $state) {
            return;
        }
        if (! $again && ! self::open($order) && in_array((string) ($session['payment_status'] ?? ''), ['processing', 'held', 'partially_paid'], true)) {
            // Paid another way or by hand, in another plugin's status, refunded or in the trash: no hold, and said for what it is.
            self::money_elsewhere($order, $session, '');

            return;
        }
        self::unpaid($order, $session);
        self::set_state($order_id, $session);
    }

    /**
     * A session that has not paid its order.
     *
     * @param  array<string, mixed>  $session
     *
     * @throws RuntimeException when WooCommerce did not change the order
     */
    private static function unpaid(WC_Order $order, array $session)
    {
        $order_id = $order->get_id();
        $id = (string) $session['id'];
        $status = (string) ($session['status'] ?? '');

        switch ((string) ($session['payment_status'] ?? '')) {
            case 'processing':
                self::hold($order, __('A payment is on the chain and waiting for confirmations. The order will move on by itself once it is final.', 'orboni-for-woocommerce'));

                return;

            case 'partially_paid':
                self::hold($order, $status === 'expired'
                    ? sprintf(
                        /* translators: 1: the amount received, 2: the amount due, each with its currency, e.g. "25.00 EUR" */
                        __('The payment page closed partly paid: %1$s of %2$s arrived in your wallet. Settle it with the buyer (send the rest back or ask for the difference); Orboni will not complete this order.', 'orboni-for-woocommerce'),
                        self::money($session, 'amount_received'),
                        self::money($session, 'amount_due')
                    )
                    : sprintf(
                        /* translators: 1: the amount received, 2: the amount due, each with its currency, e.g. "25.00 EUR" */
                        __('Partly paid so far: %1$s of %2$s. The payment page asks the buyer for the rest.', 'orboni-for-woocommerce'),
                        self::money($session, 'amount_received'),
                        self::money($session, 'amount_due')
                    ));

                return;

            case 'held':
                self::hold($order, sprintf(
                    /* translators: %s: why Orboni held the payment, e.g. "late" or "overpaid" */
                    __('The money is in your wallet but held for your review in the Orboni dashboard (reason: %s). Accept it there and this order is marked paid.', 'orboni-for-woocommerce'),
                    (string) ($session['review_reason'] ?? '—')
                ));

                return;

            case 'unpaid':
                break;

            default:
                return;
        }

        // Judged by the page as just read: its state as last applied only says what money was on it
        // (`paid`: a page that paid less than the order came to, refused).
        $was = (string) (explode(':', (string) (self::states($order)[$id] ?? ''))[1] ?? '');
        $gone = self::has_money(['payment_status' => $was]);
        $said = self::vanished_text($id);
        if (self::elsewhere($order, $id)) {
            if ($gone) {
                // Money on another of its pages keeps the order as it is.
                $order->add_order_note($said);
                self::alert($order, 'vanished:'.$id.':'.$was, $said);
            }

            return;
        }

        // Another gateway chosen since may be what it waits for now.
        $ours = $order->get_payment_method('edit') === 'orboni'
            && ($order->has_status('pending') || ($gone && $order->has_status('on-hold') && $order->get_meta(self::META_HELD) === 'yes'));
        // A newer session (the buyer came back and pressed Pay again) still counts. A page closed
        // by hand (its back link, the dashboard) leaves the order to be paid another way, or again.
        if ($status === 'expired' && empty($session['closed_at']) && $ours && (string) $order->get_meta(Orboni_WC_Gateway::META_SESSION) === $id
            && ($held = self::holder(self::fresh($order_id) ?: $order, $id)) !== null) {
            // A coin chosen on this page or another, within its hour, or another page not read yet: not given up now.
            if ($gone) {
                self::set_status($order_id, 'pending');
                $order->add_order_note($said);
                self::alert($order, 'vanished:'.$id.':'.$was, $said);
            }
            self::wait($order_id, $id, $held);
        } elseif ($status === 'expired' && empty($session['closed_at']) && $ours && (string) $order->get_meta(Orboni_WC_Gateway::META_SESSION) === $id) {
            self::$running_out = $order_id;
            try {
                self::set_status($order_id, 'cancelled');
            } finally {
                self::$running_out = 0;
            }
            $expired = __('The Orboni payment page expired with nothing paid.', 'orboni-for-woocommerce');
            $order->add_order_note($gone ? $said.' '.$expired : $expired);
            if ($gone) {
                self::alert($order, 'vanished:'.$id.':'.$was, $said);
            }
        } elseif ($gone) {
            if ($ours) {
                self::set_status($order_id, 'pending');
            }
            $order->add_order_note($said);
            self::alert($order, 'vanished:'.$id.':'.$was, $said);
        }
    }

    /** What is said when money a page had is no longer on the chain, or never confirmed. */
    private static function vanished_text($id)
    {
        return sprintf(
            /* translators: %s: Orboni checkout session id */
            __('The money that was on its way to Orboni payment page %s, or that arrived on it, is no longer on the chain, or was never confirmed: nothing is paid on that page now.', 'orboni-for-woocommerce'),
            $id
        );
    }

    /**
     * Paid in full, with nothing of it recorded yet.
     *
     * @param  array<string, mixed>  $session
     * @param  bool  $again  after a try that failed
     * @return bool whether its state is still to be kept
     *
     * @throws RuntimeException when WooCommerce did not do a step
     */
    private static function arrived(WC_Order $order, array $session, $again)
    {
        $order_id = $order->get_id();
        $id = (string) $session['id'];
        $by_hand = $order->is_paid() && ! self::open($order)
            && $order->get_payment_method('edit') === 'orboni' && (string) $order->get_transaction_id('edit') === '';

        if (! self::open($order) && ! $by_hand) {
            if ($again) {
                self::move_on($order_id, ['step' => '', 'by' => '']);
            }
            if ($order->is_paid()) {
                self::paid_twice($order, $session);
            } else {
                self::left_alone($order, $session);
            }

            return true;
        }

        $asked = (int) ($session['amount_total'] ?? 0);
        $asked_in = strtoupper((string) ($session['currency'] ?? ''));
        $currency = strtoupper((string) $order->get_currency());
        $due = Orboni_WC_Gateway::minor((float) $order->get_total(), $currency);

        // The order was edited to cost more (or another currency) after the buyer was sent to pay.
        if ($asked_in !== $currency || $asked < $due) {
            if ($again) {
                self::move_on($order_id, ['step' => '', 'by' => '']);
            }
            self::hold($order, sprintf(
                /* translators: 1: the amount the session asked, with its currency, 2: the order's total, with its currency */
                __('Orboni completed a payment of %1$s, but this order now totals %2$s. Check the order before shipping.', 'orboni-for-woocommerce'),
                Orboni_WC_Gateway::format_minor($asked, $asked_in),
                Orboni_WC_Gateway::format_minor($due, $currency)
            ));

            return true;
        }

        if ($by_hand) {
            // No gateway paid it: an admin moved it on, as one does who has seen this money.
            self::move_on($order_id, ['step' => self::BY_HAND, 'by' => $id]);
            if (! $again) {
                $order->add_order_note(self::paid_note($session));
            }
            $order->add_order_note(__('This order was moved on by hand before its Orboni payment was recorded here. Check whether the buyer also paid for it another way before sending anything back.', 'orboni-for-woocommerce'));
            self::record($order_id, $id);
            self::settle($order_id, self::PAID, $session);

            return false;
        }

        if (! $again) {
            self::move_on($order_id, ['step' => self::PAYING, 'by' => $id]);
            $order->add_order_note(self::paid_note($session));
        }
        self::grant($order_id, $session);

        return false;
    }

    /**
     * What is left of a paid order, each read back: its status, on which
     * WooCommerce runs its actions, its transaction and the date it was
     * paid. Actions that began are not run again.
     *
     * @param  array<string, mixed>  $session
     *
     * @throws RuntimeException when one of them is still not done
     */
    private static function grant($order_id, array $session)
    {
        $id = (string) $session['id'];
        $order = self::fresh($order_id);
        if (! $order) {
            throw new RuntimeException('The order is gone.');
        }

        if (! Orboni_WC_Actions::begun($order_id)) {
            if (self::open($order)) {
                self::pay($order, $id);
            } else {
                // Saved, and the request ended before its actions.
                try {
                    Orboni_WC_Actions::run($order, self::progress($order)['before'] ?: 'pending');
                } catch (Throwable $e) {
                    Orboni_WC_Log::error(sprintf('Order %d: another plugin stopped the actions of its payment: %s', $order_id, $e->getMessage()));
                }
            }
            if (! Orboni_WC_Actions::begun($order_id)) {
                throw new RuntimeException('WooCommerce did not mark the order paid.');
            }
        }

        $order = self::record($order_id, $id);
        if (Orboni_WC_Actions::stopped($order_id)) {
            Orboni_WC_Actions::finish($order);
        }

        self::settle($order_id, self::PAID, $session);
        Orboni_WC_Log::info(sprintf('Order %d: paid by session %s.', $order_id, $id));
    }

    /** `payment_complete()`, with the status the order has before it kept. @throws RuntimeException when that was not saved */
    private static function pay(WC_Order $order, $id)
    {
        $order_id = $order->get_id();
        $before = (string) $order->get_status('edit');
        if (self::progress($order)['before'] !== $before) {
            self::move_on($order_id, ['before' => $before]);
            $order = self::fresh($order_id) ?: $order;
        }

        $gateway = orboni_wc_gateway();
        if ($gateway && $order->get_payment_method('edit') !== 'orboni') {
            // The buyer chose another after this page was opened, then paid here.
            $order->set_payment_method($gateway);
        }
        try {
            Orboni_WC_Actions::pay($order, $id);
        } catch (Throwable $e) {
            Orboni_WC_Log::error(sprintf('Order %d: another plugin stopped its payment: %s', $order_id, $e->getMessage()));
        }

        $order = Orboni_WC_Actions::begun($order_id) ? null : self::fresh($order_id);
        if ($order && self::open($order) && (string) $order->get_transaction_id('edit') === $id) {
            // Where orders are posts, these can be saved without the status. Left, they would say
            // that WooCommerce had marked it paid, should an admin move it on before the next try.
            $order->set_transaction_id('');
            $order->set_date_paid(null);
            $order->save();
        }
    }

    /**
     * The order's transaction and the date it was paid, where they are not
     * saved yet.
     *
     * @return WC_Order with both in the database
     *
     * @throws RuntimeException when one of them is not there
     */
    private static function record($order_id, $id)
    {
        $recorded = static function ($order) use ($id) {
            return $order && (string) $order->get_transaction_id('edit') === $id && $order->get_date_paid('edit') !== null;
        };
        $order = self::fresh($order_id);
        if ($order && ! $recorded($order)) {
            $order->set_transaction_id($id);
            if ($order->get_date_paid('edit') === null) {
                $order->set_date_paid(time());
            }
            $order->save();
            $order = self::fresh($order_id);
        }
        if (! $recorded($order)) {
            throw new RuntimeException('WooCommerce did not save the order\'s transaction and the date it was paid.');
        }

        return $order;
    }

    /**
     * Paid, or taken back, all of it: read again for two days.
     *
     * @param  array<string, mixed>  $session
     *
     * @throws RuntimeException when the step was not saved
     */
    private static function settle($order_id, $step, array $session)
    {
        self::move_on($order_id, ['step' => $step]);
        Orboni_WC_Actions::forget($order_id);
        self::set_state($order_id, $session);
        if ($step === self::PAID) {
            // Moved on by hand earlier, or in another plugin's status: no change to a paid status tells of it now.
            self::close_later($order_id);
        }
        self::schedule_at($order_id, array_map(static function ($minutes) {
            return time() + $minutes * MINUTE_IN_SECONDS;
        }, self::CHECK_AFTER_PAID));
        // A close kept and not queued (Action Scheduler refused it) is not left to the first of those, an hour on.
        if (self::kept($order_id) !== [] && ! as_get_scheduled_actions([
            'hook' => self::CLOSE_HOOK, 'args' => ['order_id' => (int) $order_id], 'group' => self::CHECK_GROUP, 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 1,
        ], 'ids')) {
            self::check_again($order_id);
        }
    }

    /**
     * The order's status changed, and the change found in the database
     * before WooCommerce's actions for it ran. What other plugins then make
     * of the order is theirs.
     *
     * @throws RuntimeException when it was not saved
     */
    private static function set_status($order_id, $status)
    {
        $order = self::fresh($order_id);
        if ($order && $order->get_status('edit') !== $status && ! Orboni_WC_Actions::change($order, $status)) {
            $order = null;
        }
        if (! $order) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- only written to the log.
            throw new RuntimeException('WooCommerce did not change the order to '.$status.'.');
        }
    }

    /**
     * How far the order's payment got. One paid before 1.0.1 has no step:
     * what it shows tells, and an empty string is an order its admins moved.
     */
    private static function step(WC_Order $order, $paid_by)
    {
        $step = self::progress($order)['step'];
        if ($step !== '' || $paid_by === '') {
            return $step;
        }
        if (self::moved_on($order)) {
            return self::PAID;
        }

        return $order->has_status('on-hold') && (self::states($order)[$paid_by] ?? '') !== 'complete:paid' ? self::REVERSED_STEP : '';
    }

    /**
     * An order one of its sessions paid: the rest of a step that failed, its
     * money gone or back, and money on another page.
     *
     * @param  string  $paid_by  the session that paid it
     * @param  array<string, mixed>  $session
     *
     * @throws RuntimeException when WooCommerce did not do a step
     */
    private static function follow(WC_Order $order, $paid_by, array $session, $event)
    {
        $order_id = $order->get_id();
        $id = (string) $session['id'];
        $state = self::state($session);
        $paid_here = $state === 'complete:paid';
        $new = (self::states($order)[$id] ?? '') !== $state;
        $step = self::step($order, $paid_by);
        $transaction = (string) $order->get_transaction_id('edit');

        if ($id !== $paid_by && $paid_here && $new) {
            if ($step === self::REVERSING) {
                throw new RuntimeException('Its first payment, which left the chain, is still being taken back.');
            }
            if ($step === self::REVERSED_STEP && self::open($order)) {
                // The money that paid it first is gone: this pays it now.
                if (self::arrived($order, $session, false)) {
                    self::set_state($order_id, $session);
                }

                return;
            }
        }

        // Another of the order's pages; or, moved on by hand, it was paid another way before this was recorded.
        if ($id !== $paid_by || ($step === self::BY_HAND && ($order->get_payment_method('edit') !== 'orboni' || ! in_array($transaction, ['', $id], true)))) {
            if ($paid_here && $new) {
                self::paid_twice($order, $session);
                self::set_state($order_id, $session);
            } elseif ($id !== $paid_by && $new) {
                self::money_elsewhere($order, $session, $paid_by);
            }

            return;
        }

        $left = self::left_chain($session, $event);
        $grant = $paid_here && in_array($step, [self::PAYING, self::BY_HAND, self::PAYING_AGAIN, self::REVERSING, self::REVERSED_STEP], true);
        $take_back = ! $paid_here && ($step === self::REVERSING || ($left && in_array($step, [self::PAYING, self::BY_HAND, self::PAYING_AGAIN, self::PAID], true)));
        $moved_on = self::moved_on($order);
        // Refunded, cancelled or otherwise moved by an admin meanwhile: theirs.
        $ours = $step !== '' && ($moved_on
            || (in_array($step, [self::REVERSING, self::REVERSED_STEP, self::PAYING_AGAIN], true) && $order->has_status('on-hold'))
            || ($step === self::PAYING && Orboni_WC_Actions::without_change($order_id)));

        if (! $ours) {
            // Money that came back, or left, is said, before anyone sends back what never came.
            if ($grant && $new) {
                self::left_alone($order, $session);
                self::set_state($order_id, $session);
            } elseif ($left && $new) {
                self::left_note($order, $session, __('The order was left as it is.', 'orboni-for-woocommerce'));
                self::set_state($order_id, $session);
            }
        } elseif ($grant && $step === self::PAYING) {
            self::grant($order_id, $session);
        } elseif ($grant && $step === self::BY_HAND) {
            self::record($order_id, $id);
            self::settle($order_id, self::PAID, $session);
        } elseif ($grant) {
            if ($step !== self::PAYING_AGAIN) {
                self::move_on($order_id, ['step' => self::PAYING_AGAIN]);
                $order->add_order_note(sprintf(
                    /* translators: %s: Orboni session id */
                    __('Orboni shows session %s paid in full again: the order goes on as before.', 'orboni-for-woocommerce'),
                    $id
                ));
            }
            if (! $moved_on) {
                self::set_status($order_id, self::paid_status($order));
            }
            self::settle($order_id, self::PAID, $session);
        } elseif ($take_back) {
            if ($step !== self::REVERSING) {
                self::move_on($order_id, ['step' => self::REVERSING] + ($moved_on ? ['before' => (string) $order->get_status('edit')] : []));
                self::left_note($order, $session, __('Do not ship until the Orboni dashboard shows it paid again.', 'orboni-for-woocommerce'));
            }
            self::set_status($order_id, 'on-hold');
            self::settle($order_id, self::REVERSED_STEP, $session);
        }

        if ($event === self::EXTRA) {
            $text = sprintf(
                /* translators: %s: the amount received in all, with its currency */
                __('More money arrived after this order was paid: %s received in all. Orboni does not complete an order twice; send the difference back from your wallet if the buyer asks.', 'orboni-for-woocommerce'),
                self::money($session, 'amount_received')
            );
            $order->add_order_note($text);
            self::alert($order, 'extra:'.$id, $text);
        }
    }

    /** The status an order whose money is back had before it left, or the one WooCommerce gives a paid order. */
    private static function paid_status(WC_Order $order)
    {
        $before = self::progress($order)['before'];
        if ($before !== '' && Orboni_WC_Actions::registered($before) && ! in_array($before, ['on-hold', 'pending', 'failed', 'cancelled'], true)) {
            return $before;
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own, as payment_complete() has it.
        $status = (string) apply_filters('woocommerce_payment_complete_order_status', $order->needs_processing() ? 'processing' : 'completed', $order->get_id(), $order);

        return Orboni_WC_Actions::registered($status) ? $status : 'processing';
    }

    /**
     * Money that paid the order, or was about to, left the chain.
     *
     * @param  array<string, mixed>  $session
     */
    private static function left_note(WC_Order $order, array $session, $then)
    {
        $order->add_order_note(sprintf(
            /* translators: %s: the amount still counted as received, with its currency */
            __('Orboni reports that money which paid this order left the chain (a reorganisation or a double spend); %s still counts as received.', 'orboni-for-woocommerce'),
            self::money($session, 'amount_received')
        ).' '.$then);
        Orboni_WC_Log::error(sprintf('Order %d: payment reversed on session %s.', $order->get_id(), $session['id']));
    }

    /**
     * Paid in full for an order that its admins, or another plugin, moved.
     *
     * @param  array<string, mixed>  $session
     */
    private static function left_alone(WC_Order $order, array $session)
    {
        $text = sprintf(
            /* translators: 1: Orboni session id, 2: the amount received, with its currency, 3: the order's status, e.g. "Refunded" */
            __('Orboni shows session %1$s paid in full (%2$s received), but this order is %3$s. It was left as it is: send the money back to the buyer from your wallet, or record the payment by hand.', 'orboni-for-woocommerce'),
            (string) $session['id'],
            self::money($session, 'amount_received'),
            wc_get_order_status_name($order->get_status('edit'))
        );
        $order->add_order_note($text);
        self::alert($order, 'alone:'.$session['id'], $text);
    }

    /**
     * The order was paid, and this page as well: the buyer paid twice.
     *
     * @param  array<string, mixed>  $session
     */
    private static function paid_twice(WC_Order $order, array $session)
    {
        $text = sprintf(
            /* translators: 1: Orboni session id, 2: the amount received, with its currency */
            __('This order was already paid, and a second payment page (%1$s) was paid as well: %2$s. Send it back to the buyer from your wallet.', 'orboni-for-woocommerce'),
            (string) $session['id'],
            self::money($session, 'amount_received')
        );
        $order->add_order_note($text);
        Orboni_WC_Log::error(sprintf('Order %d: paid twice, again by session %s.', $order->get_id(), $session['id']));
        self::alert($order, 'paid_twice:'.$session['id'], $text);
    }

    /**
     * Money on its way, held for review, or part of a payment, on a page of
     * an order that no page is paying now (paid by another page, another
     * gateway or by hand, or taken back after its money left the chain): a
     * note, once a page and kind, and one email when something is to be
     * done. What a payment in full there would still be recorded as the
     * order's payment (an order moved on by hand with no transaction, or
     * taken back) is said as such: part of it on a page still open is asked
     * for in full there, and nothing is to be sent back yet. What completes
     * is left to its own handling: "paid as well", or the order's payment.
     *
     * @param  array<string, mixed>  $session
     * @param  string  $paid_by  the page that paid it, or an empty string
     *
     * @throws RuntimeException when its state was not kept
     */
    private static function money_elsewhere(WC_Order $order, array $session, $paid_by)
    {
        $order_id = $order->get_id();
        $id = (string) $session['id'];
        $payment = (string) ($session['payment_status'] ?? '');
        if ($payment === 'unpaid') {
            // What was on that page left the chain or never confirmed: said, and nothing more to look for there.
            $was = (string) (explode(':', (string) (self::states($order)[$id] ?? ''))[1] ?? '');
            if (self::has_money(['payment_status' => $was])) {
                if (! self::paid_by_page($order, $paid_by)) {
                    $then = __('This order does not wait for it: nothing is to be sent back for it.', 'orboni-for-woocommerce');
                } elseif (self::open($order)) {
                    // Taken back after the money that paid it left the chain: it waits again.
                    $then = __('The order still waits for its payment.', 'orboni-for-woocommerce');
                } else {
                    $then = __('Nothing was recorded for it on this order.', 'orboni-for-woocommerce');
                }
                $said = self::vanished_text($id).' '.$then;
                $order->add_order_note($said);
                self::alert($order, 'vanished:'.$id.':'.$was, $said);
                self::set_state($order_id, $session);
            }

            return;
        }
        if (! in_array($payment, ['processing', 'held', 'partially_paid'], true)) {
            return;
        }
        $waits = self::paid_by_page($order, $paid_by);
        // Refunded, or in the trash: an order nobody is to be paid for any more.
        $done = ! $order->is_paid() && ! self::moved_on($order);
        $kind = static function ($status, $payment) use ($waits) {
            if ($payment === 'processing' || $payment === 'held') {
                return $payment;
            }

            return $payment === 'partially_paid' ? ($status === 'open' && $waits ? 'asks' : 'back') : '';
        };
        [$was_status, $was_payment] = explode(':', (string) (self::states($order)[$id] ?? '')) + ['', ''];
        $now = $kind((string) ($session['status'] ?? ''), $payment);
        // Said once a kind: part paid while the page was open, then when it closed, is said again only when it changes what to do.
        if ($kind($was_status, $was_payment) !== $now) {
            $label = wc_get_order_status_name($order->get_status('edit'));
            if ($now === 'processing') {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the order's status, e.g. "Processing" */
                    __('A payment is on its way to Orboni payment page %1$s of this order, which is %2$s.', 'orboni-for-woocommerce'),
                    $id,
                    $label
                ).' '.($waits
                    ? __('Once it is final, it is recorded as this order\'s payment.', 'orboni-for-woocommerce')
                    : __('It does not pay this order: once it is final, a note here says so.', 'orboni-for-woocommerce'));
            } elseif ($now === 'held' && $waits) {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the order's status, e.g. "On hold", 3: the amount received, with its currency */
                    __('Money arrived on Orboni payment page %1$s of this order, which is %2$s: %3$s, held for your review in the Orboni dashboard. Accepted there, it is recorded as this order\'s payment.', 'orboni-for-woocommerce'),
                    $id,
                    $label,
                    self::money($session, 'amount_received')
                );
            } elseif ($now === 'held' && $done) {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the order's status, e.g. "Refunded", 3: the amount received, with its currency */
                    __('Money arrived on Orboni payment page %1$s of this order, which is %2$s: %3$s, held for your review in the Orboni dashboard. This order no longer waits for a payment: decide there, and send it back to the buyer from your wallet.', 'orboni-for-woocommerce'),
                    $id,
                    $label,
                    self::money($session, 'amount_received')
                );
            } elseif ($now === 'held') {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the order's status, e.g. "Processing", 3: the amount received, with its currency */
                    __('Money arrived on Orboni payment page %1$s of this order, which is %2$s: %3$s, held for your review in the Orboni dashboard. Decide there, and send it back to the buyer from your wallet if they paid twice.', 'orboni-for-woocommerce'),
                    $id,
                    $label,
                    self::money($session, 'amount_received')
                );
            } elseif ($now === 'asks') {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the order's status, e.g. "Processing", 3: the amount received, 4: the amount due, each with its currency */
                    __('Part of a payment arrived on Orboni payment page %1$s of this order, which is %2$s: %3$s of %4$s. The page asks the buyer for the rest, and a payment in full there is recorded as this order\'s payment: nothing is to be sent back yet.', 'orboni-for-woocommerce'),
                    $id,
                    $label,
                    self::money($session, 'amount_received'),
                    self::money($session, 'amount_due')
                );
            } else {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the order's status, e.g. "Processing", 3: the amount received, 4: the amount due, each with its currency */
                    __('Part of a payment arrived on Orboni payment page %1$s of this order, which is %2$s: %3$s of %4$s. It does not pay this order: send it back to the buyer from your wallet.', 'orboni-for-woocommerce'),
                    $id,
                    $label,
                    self::money($session, 'amount_received'),
                    self::money($session, 'amount_due')
                );
            }
            $order->add_order_note($text);
            Orboni_WC_Log::error(sprintf('Order %d: money %s on session %s of an order no page pays now.', $order_id, $payment, $id));
            if ($now === 'back' || $now === 'held') {
                self::alert($order, 'elsewhere:'.$id.':'.$now, $text);
            }
        }
        self::set_state($order_id, $session);
    }

    /**
     * Whether a payment in full on another of the order's pages would still
     * be recorded as its payment: an order moved on by hand with no
     * transaction ({@see arrived()}), or one taken back after the money that
     * paid it left the chain, which waits again ({@see follow()}).
     *
     * @param  string  $paid_by  the page that paid it, or an empty string
     */
    private static function paid_by_page(WC_Order $order, $paid_by)
    {
        if ($paid_by === '') {
            return $order->is_paid() && $order->get_payment_method('edit') === 'orboni' && (string) $order->get_transaction_id('edit') === '';
        }

        return self::open($order) && in_array(self::step($order, $paid_by), [self::REVERSING, self::REVERSED_STEP], true);
    }

    /**
     * On hold, if it waits for a payment, and a note.
     *
     * @throws RuntimeException when WooCommerce did not change the order
     */
    private static function hold(WC_Order $order, $note)
    {
        if (self::open($order) && ! $order->has_status('on-hold')) {
            $saved = self::save($order->get_id(), [self::META_HELD => 'yes']);
            if (! $saved || $saved->get_meta(self::META_HELD) !== 'yes') {
                throw new RuntimeException('That the order is put on hold for a payment was not saved.');
            }
            self::set_status($order->get_id(), 'on-hold');
        }
        $order->add_order_note($note);
    }

    /** "Paid with 25.00 USDT on TRON (25.00 USD) through Orboni, session cs_live_…." @param  array<string, mixed>  $session */
    private static function paid_note(array $session)
    {
        $payment = is_array($session['payment'] ?? null) ? $session['payment'] : [];
        $test = empty($session['livemode']) ? ' '.__('(test payment)', 'orboni-for-woocommerce') : '';
        $late = ! empty($session['paid_late']) ? ' '.__('It arrived after the payment page expired.', 'orboni-for-woocommerce') : '';

        if (isset($payment['coin'], $payment['amount'])) {
            return sprintf(
                /* translators: 1: coin amount, 2: coin, 3: network, 4: the amount it counted for, with its currency, 5: session id */
                __('Paid with %1$s %2$s on %3$s (%4$s) through Orboni, session %5$s.', 'orboni-for-woocommerce'),
                (string) $payment['amount'],
                (string) $payment['coin'],
                self::CHAIN_NAMES[(string) ($payment['chain'] ?? '')] ?? ucfirst((string) ($payment['chain'] ?? '')),
                self::money($session, 'amount_received'),
                (string) $session['id']
            ).$test.$late;
        }

        return sprintf(
            /* translators: 1: the amount, with its currency, 2: session id */
            __('Paid %1$s through Orboni, session %2$s.', 'orboni-for-woocommerce'),
            self::money($session, 'amount_received'),
            (string) $session['id']
        ).$test.$late;
    }

    /**
     * One of the session's decimal amounts with its currency: "25.00 EUR", "1500 JPY".
     *
     * @param  array<string, mixed>  $session
     */
    private static function money(array $session, $field)
    {
        $currency = strtoupper((string) ($session['currency'] ?? 'usd'));

        return number_format((float) ($session[$field] ?? 0), Orboni_WC_Gateway::decimals($currency), '.', '').' '.$currency;
    }
}
