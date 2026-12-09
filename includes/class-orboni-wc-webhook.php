<?php

defined('ABSPATH') || exit;

/**
 * `POST /wp-json/orboni/v1/webhook`: Orboni's events for this store. The
 * signature is checked, the event matched to its order, and the session read
 * back from Orboni before anything changes — the order follows the session as
 * it is now, never an old event's copy of it.
 *
 * Answers: 200 for an event taken or one that is not this store's (Orboni
 * sends every event of a project to each of its endpoints, and a non-2xx
 * would be sent again for days); 401 for a bad signature; 400 for a body that
 * is no event; 503 while the store cannot take it (no signing secret or key
 * saved, Orboni not answering, the order busy, a step WooCommerce did not
 * do): Orboni sends it again later.
 */
class Orboni_WC_Webhook
{
    public const ROUTE_NAMESPACE = 'orboni/v1';

    public const ROUTE = '/webhook';

    /** The events already taken, so a retry or a replay adds nothing twice. */
    public const META_EVENTS = '_orboni_events';

    public const EVENTS_KEPT = 30;

    public static function register()
    {
        add_action('rest_api_init', static function () {
            register_rest_route(self::ROUTE_NAMESPACE, self::ROUTE, [
                'methods' => 'POST',
                'callback' => [self::class, 'handle'],
                // Orboni's server, not a signed-in user: the signature is the check.
                'permission_callback' => '__return_true',
            ]);
        });
    }

    public static function url()
    {
        return rest_url(self::ROUTE_NAMESPACE.self::ROUTE);
    }

    public static function handle(WP_REST_Request $request)
    {
        $gateway = orboni_wc_gateway();
        $secret = $gateway ? (string) $gateway->get_option('webhook_secret') : '';
        if ($secret === '' || (string) $gateway->get_option('secret_key') === '') {
            return self::answer(503, 'not_configured');
        }

        $body = (string) $request->get_body();
        if (! Orboni_WC_Signature::verify($secret, $body, $request->get_header('webhook_signature'))) {
            Orboni_WC_Log::error('Webhook refused: the signature does not match this store\'s signing secret.');

            return self::answer(401, 'bad_signature');
        }

        $event = json_decode($body, true);
        if (! is_array($event) || ! is_string($event['type'] ?? null) || ! is_array($event['data']['object'] ?? null)) {
            return self::answer(400, 'bad_event');
        }

        $type = $event['type'];
        $object = $event['data']['object'];
        if (strpos($type, 'checkout.session.') !== 0) {
            return self::answer(200, 'ignored');
        }

        $id = (string) ($object['id'] ?? '');
        $reference = (string) ($object['client_reference_id'] ?? '');
        $site = (string) (((array) ($object['metadata'] ?? []))['woocommerce_site'] ?? '');
        if (preg_match(Orboni_WC_Api::SESSION_ID, $id) !== 1 || ! ctype_digit($reference) || $site !== Orboni_WC_Gateway::site_key()) {
            // Another store's, or a payment link's: not ours to act on.
            return self::answer(200, 'ignored');
        }

        $order_id = (int) $reference;
        try {
            $known = Orboni_WC_Order_Sync::knows($order_id, $id);
        } catch (Throwable $e) {
            // The order could not be read, which is not the same as none.
            Orboni_WC_Log::error(sprintf('Webhook %s, order %d: %s', $type, $order_id, $e->getMessage()));

            return self::answer(503, 'failed');
        }
        if (! $known) {
            Orboni_WC_Log::info(sprintf('Webhook %s for session %s: no order of this store has it.', $type, $id));

            return self::answer(200, 'ignored');
        }

        // Orboni waits for the answer: what paying the order would close is closed apart from it.
        Orboni_WC_Order_Sync::answering();
        [$result] = Orboni_WC_Order_Sync::sync($order_id, $id, $type, (string) ($event['id'] ?? ''));
        Orboni_WC_Log::info(sprintf('Webhook %s, order %d: %s.', $type, $order_id, $result));

        // Not all done: Orboni sends it again.
        if (in_array($result, ['busy', 'unavailable', 'failed'], true)) {
            return self::answer(503, $result);
        }
        if (in_array($result, ['none', 'gone'], true)) {
            // No such order, or Orboni has no such session for this key: never more so.
            return self::answer(200, 'ignored');
        }

        return self::answer(200, $result === 'applied' ? 'received' : $result);
    }

    private static function answer($code, $result)
    {
        return new WP_REST_Response(['result' => $result], $code);
    }
}
