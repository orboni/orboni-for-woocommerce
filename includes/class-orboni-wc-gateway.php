<?php

defined('ABSPATH') || exit;

/**
 * "Crypto" at checkout: the buyer is sent to Orboni's payment page, picks a
 * coin and pays to the store's own wallet; the order is marked paid by the
 * signed webhook (`Orboni_WC_Webhook`), by reading the session back when the
 * buyer returns to the "order received" page, or by a scheduled check,
 * whichever comes first.
 */
class Orboni_WC_Gateway extends WC_Payment_Gateway
{
    /**
     * The currencies Orboni takes a price in, and the decimals of each one's
     * smallest unit (ISO 4217): Orboni turns a price into dollars at the
     * rate of the day, the ECB's or the market's.
     */
    public const CURRENCIES = [
        'USD' => 2, 'EUR' => 2, 'GBP' => 2, 'CHF' => 2, 'PLN' => 2, 'CZK' => 2,
        'HUF' => 2, 'RON' => 2, 'DKK' => 2, 'SEK' => 2, 'NOK' => 2, 'ISK' => 0,
        'TRY' => 2, 'JPY' => 0, 'KRW' => 0, 'CNY' => 2, 'HKD' => 2, 'SGD' => 2,
        'INR' => 2, 'IDR' => 2, 'MYR' => 2, 'PHP' => 2, 'THB' => 2, 'ILS' => 2,
        'AUD' => 2, 'NZD' => 2, 'CAD' => 2, 'MXN' => 2, 'BRL' => 2, 'ZAR' => 2,
        'UAH' => 2, 'ARS' => 2, 'CLP' => 0, 'AED' => 2, 'SAR' => 2, 'TWD' => 2,
        'VND' => 0,
    ];

    /** Orboni's least payment is worth $1: checked here in a dollar store, by Orboni in any other. */
    public const MIN_CENTS = 100;

    /**
     * Time a payment page must still have to be reused when Pay is pressed
     * again: less, and the buyer gets a new one. A page Orboni still calls
     * open may be past its time (held open while a network cannot be read).
     */
    public const REUSE_MIN_SECONDS = 300;

    public const META_SESSION = '_orboni_session_id';

    /** Every session made for the order: a buyer may still pay an older one. */
    public const META_SESSIONS = '_orboni_session_ids';

    /** The amount the current session asks, in the currency's smallest unit. */
    public const META_AMOUNT = '_orboni_amount';

    public const META_ATTEMPT = '_orboni_attempt';

    /** Orboni puts the page's own id in its place in the addresses the buyer is sent back to. */
    public const SESSION_PLACEHOLDER = '{CHECKOUT_SESSION_ID}';

    /** The payment page's back link: WooCommerce's own address for a gateway's callback. */
    public const BACK = 'orboni_back';

    /** @var array<int, array<string, mixed>> by order: the page the buyer came back from, read before "order received" is drawn */
    private static $returned = [];

    public function __construct()
    {
        $this->id = 'orboni';
        $this->icon = (string) apply_filters('orboni_wc_icon', ORBONI_WC_URL.'assets/images/orboni.svg');
        $this->has_fields = false;
        $this->method_title = __('Orboni — crypto payments', 'orboni-for-woocommerce');
        $this->method_description = __('Buyers pay with USDT, USDC, BTC, ETH and other coins on Orboni\'s payment page. The money goes straight to your own wallets: Orboni never holds it.', 'orboni-for-woocommerce');
        $this->supports = ['products'];

        $this->init_form_fields();
        $this->init_settings();

        $this->title = (string) $this->get_option('title');
        $this->description = (string) $this->get_option('description');

        add_action('woocommerce_update_options_payment_gateways_'.$this->id, [$this, 'process_admin_options']);
    }

    public static function register()
    {
        // Before "order received" is drawn: the page the buyer left, while it is open, is where they go back to.
        add_action('template_redirect', [self::class, 'on_arrival'], 1);
        // For any payment method: a buyer who went back and chose another may still have paid here.
        add_action('woocommerce_thankyou', [self::class, 'on_return'], 1);
        add_action('woocommerce_api_'.self::BACK, [self::class, 'on_back']);
    }

    public function init_form_fields()
    {
        $this->form_fields = [
            'enabled' => [
                'title' => __('Enable', 'orboni-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __('Take crypto payments through Orboni', 'orboni-for-woocommerce'),
                'default' => 'no',
            ],
            'title' => [
                'title' => __('Title', 'orboni-for-woocommerce'),
                'type' => 'text',
                'description' => __('What the buyer sees at checkout.', 'orboni-for-woocommerce'),
                'default' => __('Crypto (USDT, USDC, BTC and more)', 'orboni-for-woocommerce'),
                'desc_tip' => true,
            ],
            'description' => [
                'title' => __('Description', 'orboni-for-woocommerce'),
                'type' => 'textarea',
                'description' => __('Shown under the title when the buyer picks it.', 'orboni-for-woocommerce'),
                'default' => __('Pay from your wallet or exchange. You will be taken to a secure payment page to choose a coin.', 'orboni-for-woocommerce'),
                'desc_tip' => true,
            ],
            'secret_key' => [
                'title' => __('Secret key', 'orboni-for-woocommerce'),
                'type' => 'password',
                'description' => __('In your Orboni dashboard, under Developers → API keys. A test key (sk_test_…) to try it, a live key (sk_live_…) for real payments.', 'orboni-for-woocommerce'),
                'default' => '',
            ],
            'webhook_secret' => [
                'title' => __('Webhook signing secret', 'orboni-for-woocommerce'),
                'type' => 'password',
                'description' => sprintf(
                    /* translators: %s: this store's webhook address */
                    __('In your Orboni dashboard, under Developers → Webhooks, add an endpoint with the address %s and paste its signing secret (whsec_…) here. Without it, orders are marked paid when the buyer comes back to your store or at the next scheduled check, which can be hours later.', 'orboni-for-woocommerce'),
                    '<code>'.esc_html(Orboni_WC_Webhook::url()).'</code>'
                ),
                'default' => '',
            ],
            'debug' => [
                'title' => __('Debug log', 'orboni-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __('Log requests to Orboni and webhooks under WooCommerce → Status → Logs', 'orboni-for-woocommerce'),
                'default' => 'no',
            ],
        ];
    }

    public function admin_options()
    {
        if (! self::supports_currency(get_woocommerce_currency())) {
            echo '<div class="notice notice-warning inline"><p>'.esc_html(sprintf(
                /* translators: 1: the store's currency code, e.g. ARS, 2: the codes Orboni takes, comma-separated */
                __('Orboni does not take prices in %1$s, this store\'s currency: crypto will not be offered at checkout. It takes %2$s.', 'orboni-for-woocommerce'),
                get_woocommerce_currency(),
                implode(', ', array_keys(self::CURRENCIES))
            )).'</p></div>';
        }

        $key = (string) $this->get_option('secret_key');
        if (strpos($key, 'sk_test_') === 0) {
            echo '<div class="notice notice-info inline"><p>'.esc_html__('Test mode: a test key makes test payments only. Open the payment page while signed in to your Orboni dashboard to simulate one.', 'orboni-for-woocommerce').'</p></div>';
        }

        parent::admin_options();
    }

    public function validate_secret_key_field($key, $value)
    {
        $value = trim((string) $value, " \t\n\r\0\x0B");
        if ($value !== '' && preg_match('/^sk_(live|test)_[A-Za-z0-9]+$/', $value) !== 1) {
            WC_Admin_Settings::add_error(__('The secret key starts with sk_live_ or sk_test_. A publishable key (pk_…) will not work here.', 'orboni-for-woocommerce'));

            return (string) $this->get_option('secret_key');
        }

        return $value;
    }

    public function validate_webhook_secret_field($key, $value)
    {
        $value = trim((string) $value, " \t\n\r\0\x0B");
        if ($value !== '' && preg_match('/^whsec_[A-Za-z0-9]+$/', $value) !== 1) {
            WC_Admin_Settings::add_error(__('The webhook signing secret starts with whsec_.', 'orboni-for-woocommerce'));

            return (string) $this->get_option('webhook_secret');
        }

        return $value;
    }

    /** Switched on, with a key, in a store whose currency Orboni takes: what any screen may ask, a cart or not. */
    public function is_configured()
    {
        return parent::is_available()
            && (string) $this->get_option('secret_key') !== ''
            && self::supports_currency(get_woocommerce_currency());
    }

    public function is_available()
    {
        if (! $this->is_configured()) {
            return false;
        }

        // A cart's or the order-pay page's total: below Orboni's minimum there is nothing to offer.
        // Elsewhere (the admin, a REST call) there is no total to read.
        $paying = absint(get_query_var('order-pay')) > 0;
        if (! $paying && ! (function_exists('WC') && WC()->cart)) {
            return true;
        }
        $total = (float) $this->get_order_total();
        $currency = get_woocommerce_currency();

        return $total <= 0 || $currency !== 'USD' || self::minor($total, $currency) >= self::MIN_CENTS;
    }

    public function process_payment($order_id)
    {
        $order = wc_get_order($order_id);
        if (! $order instanceof WC_Order) {
            return ['result' => 'failure', 'redirect' => ''];
        }

        $currency = strtoupper((string) $order->get_currency());
        if (! self::supports_currency($currency)) {
            wc_add_notice(sprintf(
                /* translators: %s: the order's currency code, e.g. ARS */
                __('Crypto payments are not taken in %s.', 'orboni-for-woocommerce'),
                $currency
            ), 'error');

            return ['result' => 'failure', 'redirect' => ''];
        }

        $amount = self::minor((float) $order->get_total(), $currency);
        if ($currency === 'USD' && $amount < self::MIN_CENTS) {
            wc_add_notice(__('This order is below the minimum for a crypto payment ($1).', 'orboni-for-woocommerce'), 'error');

            return ['result' => 'failure', 'redirect' => ''];
        }

        $api = new Orboni_WC_Api((string) $this->get_option('secret_key'));
        $read = [];

        // Money on one of the order's pages that the order does not follow yet, or that is still to come: no second page.
        foreach (array_reverse(array_slice(Orboni_WC_Order_Sync::sessions($order), -Orboni_WC_Order_Sync::PAGES_READ)) as $id) {
            $session = $read[$id] = $api->get_session($id);
            if (is_wp_error($session)) {
                // A page that cannot be read now (a timeout, Orboni's 5xx, a key it refuses) may
                // have money moving on it: no second page then. Only one Orboni has not is passed.
                if (! Orboni_WC_Api::not_found($session)) {
                    Orboni_WC_Log::error(sprintf('Order %d: could not read session %s, so no new one is made: %s', $order->get_id(), $id, $session->get_error_message()));

                    return self::unavailable();
                }
            } elseif (($session['payment_status'] ?? '') === 'partially_paid' && self::reusable($session) && self::covers($order, $session)) {
                // That page asks for the rest of what is due now.
                return ['result' => 'success', 'redirect' => $session['url']];
            } elseif (Orboni_WC_Order_Sync::pays($order, $session)) {
                Orboni_WC_Order_Sync::sync($order->get_id(), $id);

                return ['result' => 'success', 'redirect' => $this->get_return_url($order)];
            }
        }

        // Back from the payment page, or the form sent twice: the session still open
        // for this amount is reused, unless it has run out or is about to.
        $existing = (string) $order->get_meta(self::META_SESSION);
        if ($existing !== '' && (int) $order->get_meta(self::META_AMOUNT) === $amount) {
            $session = $read[$existing] ?? $api->get_session($existing);
            // A coin chosen on it: the buyer may be paying it, so it is never replaced, whatever time it has left.
            if (self::covers($order, $session) && (self::reusable($session) || (Orboni_WC_Order_Sync::picking($order, $session) && is_string($session['url'] ?? null)))) {
                return ['result' => 'success', 'redirect' => $session['url']];
            }
        }

        // The key is kept while a try fails, so a session Orboni made for a try
        // whose answer was lost is the one the next try gets.
        $attempt = (int) $order->get_meta(self::META_ATTEMPT) + 1;
        $body = $this->session_body($order, $amount, $currency);
        $session = $api->create_session($body, self::idempotency_key($order, $amount, $currency, $attempt));

        // That lost try was sent with other details (the buyer's language, an
        // edited item): Orboni refuses the key for them, and a new one is taken.
        if (is_wp_error($session) && self::error_type($session) === 'idempotency_error' && (int) (($session->get_error_data())['status'] ?? 0) === 400) {
            $attempt++;
            $session = $api->create_session($body, self::idempotency_key($order, $amount, $currency, $attempt));
        }

        if (is_wp_error($session)) {
            $type = self::error_type($session);
            Orboni_WC_Log::error(sprintf('Order %d: Orboni refused a session (%s): %s', $order->get_id(), $type, $session->get_error_message()));

            $param = is_array($session->get_error_data()) ? (string) (($session->get_error_data())['param'] ?? '') : '';
            if ($type === 'amount_too_small') {
                // Under the minimum of every network it could be paid on.
                wc_add_notice(__('This order is below the minimum amount for a crypto payment.', 'orboni-for-woocommerce'), 'error');
            } elseif ($type === 'invalid_request_error' && $param === 'amount') {
                // Outside Orboni's own limits, at either end.
                wc_add_notice(__('This amount is too small or too large for a crypto payment.', 'orboni-for-woocommerce'), 'error');
            } else {
                return self::unavailable();
            }

            return ['result' => 'failure', 'redirect' => ''];
        }

        if (! is_string($session['id'] ?? null) || ! is_string($session['url'] ?? null)) {
            Orboni_WC_Log::error(sprintf('Order %d: Orboni answered without a session id or url.', $order->get_id()));

            return self::unavailable();
        }

        // Saved before the buyer sees the page: a payment on a page the order
        // does not know would be nobody's. The same page comes back on the next try.
        try {
            $saved = Orboni_WC_Order_Sync::add_session($order->get_id(), $session['id']);
        } catch (Throwable $e) {
            Orboni_WC_Log::error(sprintf('Order %d: %s', $order->get_id(), $e->getMessage()));
            $saved = null;
        }
        if (! $saved) {
            Orboni_WC_Log::error(sprintf('Order %d: session %s was not saved with the order.', $order->get_id(), $session['id']));

            return self::unavailable();
        }

        $order = $saved;
        $order->update_meta_data(self::META_SESSION, $session['id']);
        $order->update_meta_data(self::META_AMOUNT, $amount);
        $order->update_meta_data(self::META_ATTEMPT, $attempt);
        $expires = (int) ($session['expires_at'] ?? 0) ?: time() + HOUR_IN_SECONDS;
        $order->update_meta_data(Orboni_WC_Order_Sync::META_EXPIRES, $expires);
        $order->add_order_note(sprintf(
            /* translators: %s: Orboni checkout session id */
            __('Buyer sent to the Orboni payment page (session %s).', 'orboni-for-woocommerce'),
            $session['id']
        ));
        $order->save_meta_data();
        Orboni_WC_Order_Sync::schedule($order->get_id(), $expires);

        Orboni_WC_Log::info(sprintf('Order %d: session %s for %s.', $order->get_id(), $session['id'], self::format_minor($amount, $currency)));

        return ['result' => 'success', 'redirect' => $session['url']];
    }

    /** Nothing was made for the buyer to pay on. @return array<string, string> */
    private static function unavailable()
    {
        wc_add_notice(__('Crypto payment is not available right now. Please try again in a minute or choose another payment method.', 'orboni-for-woocommerce'), 'error');

        return ['result' => 'failure', 'redirect' => ''];
    }

    /** Whether the order's payment may still be read back here: a key saved, and the order not paid and done with. */
    private static function to_read($order)
    {
        $gateway = orboni_wc_gateway();

        return $order instanceof WC_Order && $gateway && (string) $gateway->get_option('secret_key') !== ''
            && ! ($order->is_paid() && ! Orboni_WC_Order_Sync::unfinished($order));
    }

    /**
     * One of the order's own pages named by the address the buyer came back
     * by (`session`, which Orboni filled in), or an empty string.
     */
    private static function page_left(WC_Order $order)
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which page the buyer left, matched against the order's own; the order's key is checked first.
        $from = isset($_GET['session']) && is_string($_GET['session']) ? sanitize_text_field(wp_unslash($_GET['session'])) : '';

        return in_array($from, Orboni_WC_Order_Sync::sessions($order), true) ? $from : '';
    }

    /**
     * "Order received" asked for from a payment page (its address names the
     * page): that page is read back and applied before anything is drawn.
     * While it is still open with nothing or part of it paid, the buyer goes
     * back to that same page, never to a newer one: a buyer who paid an
     * older page is not sent to pay again on another.
     */
    public static function on_arrival()
    {
        if (! function_exists('is_order_received_page') || ! is_order_received_page()) {
            return;
        }
        $order = wc_get_order(absint(get_query_var('order-received')));
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the order's own key, as WooCommerce asks it of this page.
        $key = isset($_GET['key']) && is_string($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : '';
        if (! $order instanceof WC_Order || $key === '' || ! hash_equals((string) $order->get_order_key(), $key) || ! self::to_read($order)) {
            return;
        }
        $id = self::page_left($order);
        if ($id === '') {
            return;
        }

        [$result, $session] = Orboni_WC_Order_Sync::sync($order->get_id(), $id);
        if ($session === null) {
            return;
        }
        self::$returned[$order->get_id()] = $session;
        $order = wc_get_order($order->get_id());
        $payment = (string) ($session['payment_status'] ?? '');
        // Nothing paid on it while the order knows of no money elsewhere, or only part, which the page asks the rest of.
        if ($result === 'applied' && $order instanceof WC_Order && ! $order->is_paid() && self::reusable($session)
            && (($payment === 'unpaid' && $order->has_status(['pending', 'failed'])) || ($payment === 'partially_paid' && $order->has_status(['pending', 'failed', 'on-hold'])))) {
            if (self::covers($order, $session)) {
                self::redirect_to($session['url']);
            }
            // It asks less than the order comes to now (edited since): the order's own pay page makes one for what is due.
            if ($order->needs_payment()) {
                wp_safe_redirect($order->get_checkout_payment_url(), 303);
                exit;
            }
        }
    }

    /**
     * The payment page's back link (`/wc-api/orboni_back/`, with the order,
     * its key and the page). That page is read back, and closed at Orboni
     * while nobody may be paying it (this order's, open, nothing paid,
     * within its time, no coin chosen on it), so nothing arrives on it
     * later; no other page is. A page with a coin chosen on it is left open,
     * with a note: the buyer may have sent the payment from an exchange.
     * Then, as before: the checkout, whose cart is still full, or the
     * order's own pay page for an order made in the admin; the order's page
     * when it is paid, or money is on its way. A page part paid sends the
     * buyer back to it while it asks for the rest, and to the order's page
     * once it does not: the checkout would make a new order and a page for
     * the whole amount beside the money already sent.
     */
    public static function on_back()
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- a link from Orboni's payment page; the order's own key checks it.
        $order = wc_get_order(isset($_GET['order_id']) && is_string($_GET['order_id']) ? absint(wp_unslash($_GET['order_id'])) : 0);
        $key = isset($_GET['key']) && is_string($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        nocache_headers();
        if (! $order instanceof WC_Order || $key === '' || ! hash_equals((string) $order->get_order_key(), $key)) {
            wp_safe_redirect(wc_get_checkout_url(), 303);
            exit;
        }

        $order_id = $order->get_id();
        $id = self::page_left($order) ?: (string) $order->get_meta(self::META_SESSION);
        $session = null;
        if ($id !== '' && self::to_read($order)) {
            $gateway = orboni_wc_gateway();
            $api = new Orboni_WC_Api($gateway ? (string) $gateway->get_option('secret_key') : '');
            [$result, $session] = Orboni_WC_Order_Sync::sync($order_id, $id);
            if ($result === 'busy') {
                // The webhook is applying it: read only to know where the buyer goes.
                $read = $api->get_session($id);
                $session = is_wp_error($read) ? null : $read;
            }
            $order = wc_get_order($order_id);
            if ($result === 'applied' && $order instanceof WC_Order && Orboni_WC_Order_Sync::picking($order, $session)) {
                // An address was shown: the buyer may have sent to it from an exchange. Left open; said once.
                if (Orboni_WC_Order_Sync::spare($order_id, $id)) {
                    $order->add_order_note(sprintf(
                        /* translators: %s: Orboni checkout session id */
                        __('The buyer went back from the Orboni payment page (session %s) after choosing a coin on it, so it was left open: they may have sent the payment from an exchange. A payment that arrives on it still pays this order.', 'orboni-for-woocommerce'),
                        $id
                    ));
                }
            } elseif ($result === 'applied' && $order instanceof WC_Order && Orboni_WC_Order_Sync::untouched($order, $session)) {
                // Nobody may be paying it: closed, so it cannot be paid after the buyer chose to pay again or another way.
                $closed = $api->expire_session($id);
                if (is_wp_error($closed)) {
                    Orboni_WC_Log::error(sprintf('Order %d: the buyer went back, but session %s could not be closed: %s', $order_id, $id, $closed->get_error_message()));
                } else {
                    // Paid in the meantime, it is answered as it is: the order follows that.
                    [, $read] = Orboni_WC_Order_Sync::sync($order_id, $id);
                    $session = $read !== null ? $read : $closed;
                    // Orboni answers a page it would not close as it is: only closed_at says it was.
                    if (! empty($closed['closed_at'])) {
                        $order->add_order_note(sprintf(
                            /* translators: %s: Orboni checkout session id */
                            __('The buyer went back from the Orboni payment page (session %s), which was closed, so it can no longer be paid.', 'orboni-for-woocommerce'),
                            $id
                        ));
                    }
                }
            }
        }

        $order = wc_get_order($order_id);
        $payment = is_array($session) ? (string) ($session['payment_status'] ?? '') : '';
        if ($order instanceof WC_Order && ! $order->is_paid() && $payment === 'partially_paid' && self::reusable($session) && self::covers($order, $session)) {
            // That page asks for the rest of what is due now.
            self::redirect_to($session['url']);
        }
        if ($order instanceof WC_Order && ($order->is_paid() || in_array($payment, ['processing', 'partially_paid', 'held', 'paid'], true))) {
            wp_safe_redirect($order->get_checkout_order_received_url(), 303);
            exit;
        }
        wp_safe_redirect($order instanceof WC_Order ? self::choose_again_url($order) : wc_get_checkout_url(), 303);
        exit;
    }

    /** Where a buyer chooses another way to pay: the checkout, whose cart is still full, or the order's own pay page for an order made in the admin. */
    private static function choose_again_url(WC_Order $order)
    {
        return in_array($order->get_created_via(), ['checkout', 'store-api'], true)
            ? wc_get_checkout_url()
            : $order->get_checkout_payment_url();
    }

    /** To Orboni's payment page: its host is allowed for this one redirect. */
    private static function redirect_to($url)
    {
        $host = (string) wp_parse_url($url, PHP_URL_HOST);
        add_filter('allowed_redirect_hosts', static function ($hosts) use ($host) {
            $hosts[] = $host;

            return $hosts;
        });

        wp_safe_redirect($url, 303);
        exit;
    }

    /**
     * The buyer is back on "order received": its session is read (the older
     * ones too, while none has money on it), so the order is right even
     * before the webhook comes, or without one. The page the buyer came
     * back from was read already, when the address named it.
     */
    public static function on_return($order_id)
    {
        $order = wc_get_order($order_id);
        if (! self::to_read($order)) {
            return;
        }

        $session = self::$returned[(int) $order_id] ?? null;
        if ($session === null || ! Orboni_WC_Order_Sync::has_money($session)) {
            $session = Orboni_WC_Order_Sync::returned($order);
        }
        $payment = $session ? (string) ($session['payment_status'] ?? '') : '';
        $order = wc_get_order($order_id);
        // Confirmed by that payment once it is final: the order still takes one, and the page asks what is due now.
        $pays = $order instanceof WC_Order && self::covers($order, $session)
            && (Orboni_WC_Order_Sync::unfinished($order) || Orboni_WC_Order_Sync::takes_payment($order));
        // Paid, and the order could not follow it yet: a later check does.
        if ($payment === 'processing' || ($payment === 'paid' && $order instanceof WC_Order && Orboni_WC_Order_Sync::unfinished($order))) {
            echo '<p class="orboni-wc-waiting">'.esc_html($pays
                ? __('Your payment is on its way. The order will be confirmed as soon as the network confirms the transfer — you can close this page.', 'orboni-for-woocommerce')
                : __('Your payment is on its way. Once the network confirms the transfer, the store will look at it and be in touch about this order.', 'orboni-for-woocommerce')).'</p>';
        } elseif ($payment === 'held') {
            echo '<p class="orboni-wc-waiting">'.esc_html($pays
                ? __('Your payment has arrived and the store is checking it. You will hear from the store once the order is confirmed.', 'orboni-for-woocommerce')
                : __('Your payment has arrived and the store is checking it. You will hear from the store about this order.', 'orboni-for-woocommerce')).'</p>';
        }
    }

    /** @return array<string, mixed> */
    private function session_body(WC_Order $order, $amount, $currency)
    {
        $email = (string) $order->get_billing_email();
        $body = [
            'amount' => $amount,
            'currency' => strtolower($currency),
            'description' => self::fit(self::items($order), 250),
            'details' => self::fit(sprintf(
                /* translators: 1: order number, 2: store name */
                __('Order %1$s at %2$s', 'orboni-for-woocommerce'),
                $order->get_order_number(),
                wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES)
            ), 500),
            'client_reference_id' => (string) $order->get_id(),
            'customer_email' => is_email($email) ? $email : null,
            'locale' => str_replace('_', '-', determine_locale()),
            // Orboni puts the page's own id in place of the placeholder: the buyer comes back to the page they left.
            'success_url' => self::with_page($this->get_return_url($order)),
            // Back to choose another way to pay, through on_back(), which closes that page.
            'cancel_url' => self::with_page(add_query_arg([
                'order_id' => (string) $order->get_id(),
                'key' => rawurlencode((string) $order->get_order_key()),
            ], WC()->api_request_url(self::BACK))),
            'metadata' => [
                'woocommerce_order_id' => (string) $order->get_id(),
                'woocommerce_order_number' => (string) $order->get_order_number(),
                'woocommerce_site' => self::site_key(),
            ],
        ];

        return array_filter($body, static function ($value) {
            return $value !== null && $value !== '';
        });
    }

    /** The address with the page's placeholder, added as it is: its braces are what Orboni looks for. */
    private static function with_page($url)
    {
        return $url.(strpos((string) $url, '?') === false ? '?' : '&').'session='.self::SESSION_PLACEHOLDER;
    }

    /** "Blue mug × 2, Tea" — what the payment page shows as the purchase. */
    private static function items(WC_Order $order)
    {
        $names = [];
        foreach ($order->get_items() as $item) {
            $name = trim(wp_strip_all_tags((string) $item->get_name()), " \t\n\r\0\x0B");
            $quantity = (int) $item->get_quantity();
            $names[] = $quantity > 1 ? $name.' × '.$quantity : $name;
        }

        return implode(', ', array_filter($names));
    }

    /**
     * At most `$max` characters, cut at a word with an ellipsis. Only the
     * multibyte functions WordPress provides without mbstring
     * (`mb_strlen()`, `mb_substr()`); the space looked for is one byte.
     */
    private static function fit($text, $max)
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) $text), " \t\n\r\0\x0B");
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max - 1);
        $space = strrpos($cut, ' ');
        if ($space !== false && mb_strlen(substr($cut, 0, $space)) > $max / 2) {
            $cut = substr($cut, 0, $space);
        }

        return rtrim($cut, ' ,.;:').'…';
    }

    /**
     * The store, the order, the amount and the try. The order's own random key
     * is in it too: a store restored from a backup numbers its orders again,
     * and Orboni keeps a key a day.
     */
    private static function idempotency_key(WC_Order $order, $amount, $currency, $attempt)
    {
        $instance = substr(hash('sha256', (string) $order->get_order_key()), 0, 8);

        return sprintf('wc-%s-%d-%s-%d%s-%d', self::site_key(), $order->get_id(), $instance, $amount, strtolower($currency), $attempt);
    }

    /**
     * A page that asks what the order comes to now, in its currency: a
     * buyer sent to it is never asked for less than is due (an order an
     * admin edited after the page was made).
     *
     * @param  mixed  $session
     */
    public static function covers(WC_Order $order, $session)
    {
        return is_array($session)
            && strtoupper((string) ($session['currency'] ?? '')) === strtoupper((string) $order->get_currency())
            && (int) ($session['amount_total'] ?? 0) >= self::minor((float) $order->get_total(), (string) $order->get_currency());
    }

    /**
     * A session the buyer can still pay on: open, with its page, and more
     * than REUSE_MIN_SECONDS before it runs out.
     *
     * @param  mixed  $session
     */
    private static function reusable($session)
    {
        return is_array($session)
            && ($session['status'] ?? '') === 'open'
            && is_string($session['url'] ?? null)
            && (int) ($session['expires_at'] ?? 0) > time() + self::REUSE_MIN_SECONDS;
    }

    private static function error_type(WP_Error $error)
    {
        $data = $error->get_error_data();

        return is_array($data) ? (string) ($data['type'] ?? '') : '';
    }

    public static function supports_currency($currency)
    {
        return isset(self::CURRENCIES[strtoupper((string) $currency)]);
    }

    public static function decimals($currency)
    {
        return self::CURRENCIES[strtoupper((string) $currency)] ?? 2;
    }

    /** A price in the currency's smallest unit, as Orboni takes it: 1250 for 12.50 EUR, 1500 for 1500 JPY. */
    public static function minor($amount, $currency)
    {
        return (int) round(((float) $amount) * (10 ** self::decimals($currency)));
    }

    /** "12.50 EUR" for 1250 euro cents, "1500 JPY" for 1500 yen. */
    public static function format_minor($amount, $currency)
    {
        $decimals = self::decimals($currency);

        return number_format(((int) $amount) / (10 ** $decimals), $decimals, '.', '').' '.strtoupper((string) $currency);
    }

    /**
     * This store among others on the same Orboni project: in the idempotency
     * key and the session's metadata, so two stores' order 42 never meet.
     * The home address as saved, not `home_url()`, which a language plugin
     * (WPML's or Polylang's language folders) or a request over https
     * changes from one request to the next: a page made in the buyer's
     * request would read as another store's in the webhook's.
     */
    public static function site_key()
    {
        return substr(hash('sha256', untrailingslashit((string) get_option('home'))), 0, 12);
    }

    /**
     * The marker 1.0.3 and before put on their pages: a hash of `home_url()`
     * as this request has it. Still taken as this store's, so a page open,
     * or with money on its way, when the plugin was updated is never left
     * behind.
     */
    public static function legacy_site_key()
    {
        return substr(hash('sha256', (string) home_url()), 0, 12);
    }

    /** Whether a session's store marker is this store's: the one made now, or the one before 1.0.4. @param  mixed  $marker */
    public static function is_site($marker)
    {
        $marker = is_string($marker) ? $marker : '';

        return $marker !== '' && ($marker === self::site_key() || $marker === self::legacy_site_key());
    }
}
