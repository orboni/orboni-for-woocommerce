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
 *   payment is gone, back to pending;
 * - expired with nothing paid → cancelled, if it is still the order's own
 *   session, it ran out by itself (not closed by its back link) and the
 *   order still waits for it; a payment that arrives late then pays it;
 * - cancelled otherwise (an admin, WooCommerce's time limit, the buyer), in
 *   the trash or deleted for good → its pages that can still be paid, with
 *   no money on its way, are closed at Orboni ({@see close_pages()});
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

    public static function register()
    {
        add_action(self::CHECK_HOOK, [self::class, 'check']);
        add_filter('woocommerce_cancel_unpaid_order', [self::class, 'keep_unpaid'], 10, 2);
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

    /** A scheduled read-back: the order's pages, the oldest first. */
    public static function check($order_id)
    {
        $gateway = orboni_wc_gateway();
        $order = wc_get_order($order_id);
        if (! $order instanceof WC_Order || ! $gateway || (string) $gateway->get_option('secret_key') === '') {
            return;
        }

        foreach (array_slice(self::sessions($order), -self::PAGES_READ) as $id) {
            self::sync($order->get_id(), $id);
        }
    }

    /**
     * WooCommerce cancels an order unpaid after "Hold stock" minutes (60 by
     * default). An Orboni order waits instead while its payment page is open
     * and an hour past it (KEEP_UNPAID_AFTER_EXPIRY): what was sent in time
     * may still confirm, and a check after the page's end cancels it if
     * nothing came. So does an order whose payment is here and could not be
     * recorded yet. Its stock is not held longer: once WooCommerce cancels
     * it, {@see cancelled()} closes its pages, and money that arrives late
     * is held for the merchant's review.
     */
    public static function keep_unpaid($cancel, $order)
    {
        if (! $order instanceof WC_Order) {
            return $cancel;
        }
        if (self::unfinished($order)) {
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
            self::close_pages($order, 'cancelled', true);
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
     * @param  string  $why  for the log: "cancelled", "in the trash" or "deleted"
     * @param  bool  $noted  whether the order takes notes: not while it is deleted
     */
    private static function close_pages(WC_Order $order, $why, $noted)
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

    /** Whether money arrived, or is on its way, on another of the order's pages. */
    private static function elsewhere(WC_Order $order, $id)
    {
        foreach (self::states($order) as $page => $state) {
            if ($page !== $id && self::has_money(['payment_status' => explode(':', $state)[1] ?? ''])) {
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
            && (string) (((array) ($session['metadata'] ?? []))['woocommerce_site'] ?? '') === Orboni_WC_Gateway::site_key();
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

        if (self::elsewhere($order, $id)) {
            return;
        }

        $gone = self::has_money(['payment_status' => explode(':', self::states($order)[$id] ?? '')[1] ?? '']);
        // Another gateway chosen since may be what it waits for now.
        $ours = $order->get_payment_method('edit') === 'orboni'
            && ($order->has_status('pending') || ($gone && $order->has_status('on-hold') && $order->get_meta(self::META_HELD) === 'yes'));
        // A newer session (the buyer came back and pressed Pay again) still counts. A page closed
        // by hand (its back link, the dashboard) leaves the order to be paid another way, or again.
        if ($status === 'expired' && empty($session['closed_at']) && $ours && (string) $order->get_meta(Orboni_WC_Gateway::META_SESSION) === $id) {
            self::$running_out = $order_id;
            try {
                self::set_status($order_id, 'cancelled');
            } finally {
                self::$running_out = 0;
            }
            $order->add_order_note(__('The Orboni payment page expired with nothing paid.', 'orboni-for-woocommerce'));
        } elseif ($gone) {
            if ($ours) {
                self::set_status($order_id, 'pending');
            }
            $order->add_order_note(__('The payment that had come is no longer on the chain: nothing is paid on that page.', 'orboni-for-woocommerce'));
        }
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
        self::schedule_at($order_id, array_map(static function ($minutes) {
            return time() + $minutes * MINUTE_IN_SECONDS;
        }, self::CHECK_AFTER_PAID));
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
            $order->add_order_note(sprintf(
                /* translators: %s: the amount received in all, with its currency */
                __('More money arrived after this order was paid: %s received in all. Orboni does not complete an order twice; send the difference back from your wallet if the buyer asks.', 'orboni-for-woocommerce'),
                self::money($session, 'amount_received')
            ));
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
        $order->add_order_note(sprintf(
            /* translators: 1: Orboni session id, 2: the amount received, with its currency, 3: the order's status, e.g. "Refunded" */
            __('Orboni shows session %1$s paid in full (%2$s received), but this order is %3$s. It was left as it is.', 'orboni-for-woocommerce'),
            (string) $session['id'],
            self::money($session, 'amount_received'),
            wc_get_order_status_name($order->get_status('edit'))
        ));
    }

    /**
     * The order was paid, and this page as well: the buyer paid twice.
     *
     * @param  array<string, mixed>  $session
     */
    private static function paid_twice(WC_Order $order, array $session)
    {
        $order->add_order_note(sprintf(
            /* translators: 1: Orboni session id, 2: the amount received, with its currency */
            __('This order was already paid, and a second payment page (%1$s) was paid as well: %2$s. Send it back to the buyer from your wallet.', 'orboni-for-woocommerce'),
            (string) $session['id'],
            self::money($session, 'amount_received')
        ));
        Orboni_WC_Log::error(sprintf('Order %d: paid twice, again by session %s.', $order->get_id(), $session['id']));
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
