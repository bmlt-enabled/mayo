<?php

namespace BmltEnabled\Mayo\Rest\Helpers;

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Anti-bot checks for the public submission endpoints (#364).
 *
 * The public forms post to /submit-event and /submit-announcement without
 * being logged in, so a REST nonce can't tell a form submission from a bot:
 * nonces are tied to the user session, and on cached pages they go stale.
 * Instead, each submission must pass three cache-safe checks:
 *
 * 1. Honeypot: a hidden field that people never see and must stay empty.
 * 2. Form token: a signed, single-use token the form fetches from
 *    GET /form-token when it loads (the REST response isn't page-cached).
 *    It must be at least a few seconds old (a person filling in the form)
 *    and not older than its lifetime.
 * 3. Rate limit: a per-IP cap on submissions, kept in transients.
 *
 * Users who can edit posts skip the checks, so authenticated integrations
 * keep working. Sites can add their own check (a captcha, say) through the
 * `mayo_validate_submission` filter.
 */
class SubmissionGuard {

    /** Request field holding the signed form token. */
    const TOKEN_FIELD = 'mayo_form_token';

    /** Honeypot field name; must be submitted empty (or not at all). */
    const HONEYPOT_FIELD = 'mayo_website';

    /** Default minimum seconds between loading the form and submitting it. */
    const DEFAULT_MIN_FILL_SECONDS = 3;

    /** Default token lifetime in seconds. */
    const DEFAULT_TOKEN_TTL = 43200; // 12 hours

    /** Default number of submissions allowed per IP per window. */
    const DEFAULT_RATE_LIMIT = 10;

    /** Default rate-limit window in seconds. */
    const DEFAULT_RATE_WINDOW = 3600; // 1 hour

    /**
     * Register the GET /form-token route.
     */
    public static function register_routes() {
        register_rest_route('event-manager/v1', '/form-token', [
            'methods' => 'GET',
            'callback' => [__CLASS__, 'get_form_token'],
            'permission_callback' => '__return_true',
        ]);
    }

    /**
     * Return a fresh form token. The response must never be cached, since
     * each token is single-use.
     *
     * @return \WP_REST_Response
     */
    public static function get_form_token() {
        $response = new \WP_REST_Response([
            'token' => self::issue_token(),
            'min_fill_seconds' => self::min_fill_seconds(),
            'expires_in' => self::token_ttl(),
        ], 200);
        $response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        $response->header('Pragma', 'no-cache');
        $response->header('Expires', '0');
        return $response;
    }

    /**
     * Create a signed token: "<issued_at>.<random>.<signature>".
     *
     * @param int|null $issued_at Unix time the token was issued; defaults to now.
     * @return string
     */
    public static function issue_token($issued_at = null) {
        $issued_at = $issued_at === null ? time() : (int) $issued_at;
        $random = bin2hex(random_bytes(12));
        return $issued_at . '.' . $random . '.' . self::sign($issued_at, $random);
    }

    /**
     * permission_callback for the public submit routes.
     *
     * @param \WP_REST_Request $request
     * @param string $form Form identifier, e.g. 'event' or 'announcement'.
     * @return true|\WP_Error
     */
    public static function check($request, $form) {
        if (!apply_filters('mayo_submission_guard_enabled', true, $form, $request)) {
            return true;
        }

        // Editors and admins (cookie + nonce, or application passwords) are trusted.
        if (current_user_can('edit_posts')) {
            return true;
        }

        $honeypot = $request->get_param(self::HONEYPOT_FIELD);
        if ($honeypot !== null && $honeypot !== '') {
            return self::error('mayo_submission_rejected', __('Your submission could not be accepted.', 'mayo-events-manager'), 400);
        }

        $token = $request->get_param(self::TOKEN_FIELD);
        $token_check = self::verify_token(is_string($token) ? $token : '');
        if (is_wp_error($token_check)) {
            return $token_check;
        }

        $rate_check = self::check_rate_limit($form);
        if (is_wp_error($rate_check)) {
            return $rate_check;
        }

        /**
         * Last chance for a site to reject a submission, e.g. with a captcha.
         * Return a WP_Error to reject it.
         */
        $custom = apply_filters('mayo_validate_submission', true, $request, $form);
        if (is_wp_error($custom)) {
            return $custom;
        }
        if ($custom !== true) {
            return self::error('mayo_submission_rejected', __('Your submission could not be accepted.', 'mayo-events-manager'), 400);
        }

        self::mark_token_used($token);
        self::record_submission();

        return true;
    }

    /**
     * Check a token's signature, age and whether it was already used.
     *
     * @param string $token
     * @return true|\WP_Error
     */
    public static function verify_token($token) {
        $parts = explode('.', (string) $token);
        // "0123" would pass the signature check but not match the used token "123".
        if (count($parts) !== 3 || (string) (int) $parts[0] !== $parts[0] || $parts[1] === '' || $parts[2] === '') {
            return self::error('mayo_form_token_missing', __('Your form session is missing or invalid. Please reload the page and try again.', 'mayo-events-manager'), 400);
        }

        list($issued_at, $random, $signature) = $parts;
        $issued_at = (int) $issued_at;

        if (!hash_equals(self::sign($issued_at, $random), $signature)) {
            return self::error('mayo_form_token_invalid', __('Your form session is missing or invalid. Please reload the page and try again.', 'mayo-events-manager'), 400);
        }

        $age = time() - $issued_at;
        if ($age < self::min_fill_seconds()) {
            return self::error('mayo_form_too_fast', __('The form was submitted too quickly. Please wait a moment and try again.', 'mayo-events-manager'), 400);
        }
        if ($age > self::token_ttl()) {
            return self::error('mayo_form_token_expired', __('Your form session has expired. Please submit the form again.', 'mayo-events-manager'), 400);
        }

        if (get_transient(self::used_token_key($token)) !== false) {
            return self::error('mayo_form_token_used', __('This form was already submitted. Please submit the form again.', 'mayo-events-manager'), 400);
        }

        return true;
    }

    /**
     * Enforce the per-IP submission limit.
     *
     * @param string $form
     * @return true|\WP_Error
     */
    public static function check_rate_limit($form = '') {
        $limit = (int) apply_filters('mayo_submission_rate_limit', self::DEFAULT_RATE_LIMIT, $form);
        if ($limit <= 0) {
            return true;
        }

        $record = get_transient(self::rate_key());
        if (is_array($record) && isset($record['count'], $record['start'])
            && (time() - (int) $record['start']) < self::rate_window()
            && (int) $record['count'] >= $limit) {
            return self::error('mayo_rate_limited', __('Too many submissions from your network. Please try again later.', 'mayo-events-manager'), 429);
        }

        return true;
    }

    /**
     * Count an accepted submission against the client's IP.
     */
    private static function record_submission() {
        $key = self::rate_key();
        $window = self::rate_window();
        $now = time();
        $record = get_transient($key);

        if (!is_array($record) || !isset($record['count'], $record['start']) || ($now - (int) $record['start']) >= $window) {
            $record = ['count' => 0, 'start' => $now];
        }
        $record['count'] = (int) $record['count'] + 1;

        $remaining = max(1, $window - ($now - (int) $record['start']));
        set_transient($key, $record, $remaining);
    }

    /**
     * Remember a token so it can't be replayed for the rest of its lifetime.
     *
     * @param string $token
     */
    private static function mark_token_used($token) {
        set_transient(self::used_token_key($token), 1, self::token_ttl());
    }

    /**
     * The client IP used for rate limiting. Sites behind a trusted proxy can
     * return the forwarded address through the `mayo_submission_client_ip` filter.
     *
     * @return string
     */
    public static function client_ip() {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        $ip = (string) apply_filters('mayo_submission_client_ip', $ip);
        return $ip !== '' ? $ip : 'unknown';
    }

    private static function sign($issued_at, $random) {
        return hash_hmac('sha256', 'mayo-form|' . (int) $issued_at . '|' . $random, wp_salt('nonce'));
    }

    private static function used_token_key($token) {
        return 'mayo_ft_' . md5((string) $token);
    }

    private static function rate_key() {
        return 'mayo_rl_' . md5(self::client_ip());
    }

    private static function min_fill_seconds() {
        return max(0, (int) apply_filters('mayo_submission_min_fill_seconds', self::DEFAULT_MIN_FILL_SECONDS));
    }

    private static function token_ttl() {
        return max(60, (int) apply_filters('mayo_submission_token_ttl', self::DEFAULT_TOKEN_TTL));
    }

    private static function rate_window() {
        return max(1, (int) apply_filters('mayo_submission_rate_window', self::DEFAULT_RATE_WINDOW));
    }

    private static function error($code, $message, $status) {
        return new \WP_Error($code, $message, ['status' => $status]);
    }
}
