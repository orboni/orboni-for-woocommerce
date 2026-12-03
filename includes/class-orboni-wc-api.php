<?php

defined('ABSPATH') || exit;

/**
 * Orboni's API, as much of it as a store needs: make a checkout session,
 * read one back, close one. `Authorization: Bearer sk_…`, JSON both ways.
 */
class Orboni_WC_Api
{
    public const SESSION_ID = '/^cs_(live|test)_[A-Za-z0-9]+$/';

    /** Seconds Orboni's own "updating, retry" answer may make a buyer wait, once. */
    private const MAX_RETRY_AFTER = 5;

    /** Seconds a quick request waits for Orboni's answer. */
    private const QUICK_TIMEOUT = 5;

    /**
     * Set once a quick request found Orboni unreachable (no answer, or its
     * 5xx): no more quick requests are sent in this PHP request.
     *
     * @var bool
     */
    private static $unreachable = false;

    /** @var string */
    private $secret;

    /** @var string */
    private $base;

    /** @var bool */
    private $quick;

    /**
     * @param  bool  $quick  asked while someone waits for something else, such as an order's new status
     *                       saved: one try, a short wait, and none once Orboni was not reached in this request
     */
    public function __construct($secret, $quick = false)
    {
        $this->secret = (string) $secret;
        $this->quick = (bool) $quick;
        // A filter, not a setting: only for trying the plugin against another Orboni.
        $this->base = untrailingslashit((string) apply_filters('orboni_wc_api_url', 'https://orboni.com'));
    }

    /**
     * A new checkout session. The key makes a retry return the session the
     * first try made instead of a second one.
     *
     * @return array<string, mixed>|WP_Error
     */
    public function create_session(array $body, $idempotency_key)
    {
        return $this->request('POST', '/v1/checkout/sessions', $body, ['Idempotency-Key' => (string) $idempotency_key]);
    }

    /** @return array<string, mixed>|WP_Error */
    public function get_session($id)
    {
        if (! is_string($id) || preg_match(self::SESSION_ID, $id) !== 1) {
            return new WP_Error('orboni_bad_session_id', 'Not an Orboni checkout session id.');
        }

        return $this->request('GET', '/v1/checkout/sessions/'.rawurlencode($id));
    }

    /**
     * Closes a session's page, so nobody can pay it any more: an open one,
     * or one that ran out and could still be paid late. Orboni answers with
     * the session as it is then (paid meanwhile, it stays paid).
     *
     * @return array<string, mixed>|WP_Error
     */
    public function expire_session($id)
    {
        if (! is_string($id) || preg_match(self::SESSION_ID, $id) !== 1) {
            return new WP_Error('orboni_bad_session_id', 'Not an Orboni checkout session id.');
        }

        return $this->request('POST', '/v1/checkout/sessions/'.rawurlencode($id).'/expire', []);
    }

    /**
     * Orboni has no such session (another key's mode, a site moved): nothing
     * can be paid on it. Any other error may hide money on its way.
     */
    public static function not_found(WP_Error $error)
    {
        $data = $error->get_error_data();

        return $error->get_error_code() === 'orboni_bad_session_id' || (is_array($data) && (int) ($data['status'] ?? 0) === 404);
    }

    /** @return array<string, mixed>|WP_Error */
    private function request($method, $path, $body = null, array $headers = [])
    {
        if ($this->quick && self::$unreachable) {
            return new WP_Error('orboni_unreachable', 'Orboni could not be reached earlier in this request, so it was not asked again.');
        }

        $args = [
            'method' => $method,
            'timeout' => $this->quick ? self::QUICK_TIMEOUT : 20,
            'redirection' => 0,
            'headers' => array_merge([
                'Authorization' => 'Bearer '.$this->secret,
                'Accept' => 'application/json',
                'User-Agent' => 'orboni-for-woocommerce/'.ORBONI_WC_VERSION.'; WordPress/'.get_bloginfo('version'),
            ], $headers),
        ];
        if ($body !== null) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = wp_json_encode($body);
        }

        // A GET, or a POST under an idempotency key, can be sent twice safely; a quick one is sent once.
        $retryable = ! $this->quick && ($method === 'GET' || isset($headers['Idempotency-Key']));
        $response = null;
        for ($try = 0; $try < 2; $try++) {
            $response = wp_remote_request($this->base.$path, $args);
            if (is_wp_error($response)) {
                if ($retryable && $try === 0) {
                    continue;
                }
                break;
            }
            // Orboni's own deploy: a few seconds' "503, retry after".
            if ((int) wp_remote_retrieve_response_code($response) === 503 && $retryable && $try === 0) {
                $wait = (int) wp_remote_retrieve_header($response, 'retry-after');
                sleep(min(max($wait, 1), self::MAX_RETRY_AFTER));

                continue;
            }
            break;
        }

        $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
        if ($this->quick && (is_wp_error($response) || $code >= 500)) {
            self::$unreachable = true;
        }
        if (is_wp_error($response)) {
            return $response;
        }
        $data = json_decode((string) wp_remote_retrieve_body($response), true);
        if ($code >= 200 && $code < 300 && is_array($data)) {
            return $data;
        }

        $type = is_array($data) && isset($data['error']['type']) ? (string) $data['error']['type'] : 'http_'.$code;
        $message = is_array($data) && isset($data['error']['message']) ? (string) $data['error']['message'] : 'Orboni answered HTTP '.$code.'.';

        $param = is_array($data) && is_string($data['error']['param'] ?? null) ? $data['error']['param'] : '';

        return new WP_Error('orboni_'.$type, $message, ['status' => $code, 'type' => $type, 'param' => $param]);
    }
}
