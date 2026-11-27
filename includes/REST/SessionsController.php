<?php
/**
 * Session REST endpoints.
 *
 * @package ProofmentWebsiteClientFeedback
 */

namespace Herospace\ProofmentWebsiteClientFeedback\REST;

use Herospace\ProofmentWebsiteClientFeedback\Capabilities;
use Herospace\ProofmentWebsiteClientFeedback\Database\Repository;
use Herospace\ProofmentWebsiteClientFeedback\Security\PermissionService;
use Herospace\ProofmentWebsiteClientFeedback\Security\RateLimiter;
use Herospace\ProofmentWebsiteClientFeedback\Security\Sanitizer;
use Herospace\ProofmentWebsiteClientFeedback\Security\TokenService;
use Herospace\ProofmentWebsiteClientFeedback\Database\RoundSummary;
use WP_Error;
use WP_REST_Request;

if (!defined('ABSPATH')) {
    exit;
}

class SessionsController
{
    private Repository $repository;
    private PermissionService $permissions;
    private TokenService $tokens;

    public function __construct()
    {
        $this->repository = new Repository();
        $this->permissions = new PermissionService();
        $this->tokens = new TokenService();
    }

    public function register(): void
    {
        register_rest_route(Routes::NAMESPACE, '/review/summary', [
            'methods' => 'GET',
            'permission_callback' => [$this, 'summary_allowed'],
            'callback' => [$this, 'round_summary'],
        ]);

        register_rest_route(Routes::NAMESPACE, '/review/exchange', [
            'methods' => 'POST',
            'callback' => [$this, 'exchange_token'],
            'permission_callback' => [$this, 'can_exchange_review_token'],
        ]);

        register_rest_route(Routes::NAMESPACE, '/review/invite-state', [
            'methods' => 'POST',
            'callback' => [$this, 'invite_state'],
            'permission_callback' => [$this, 'can_check_invite_state'],
        ]);

        register_rest_route(Routes::NAMESPACE, '/review/invite-bootstrap', [
            'methods' => 'POST',
            'callback' => [$this, 'invite_bootstrap'],
            'permission_callback' => [$this, 'can_bootstrap_invite'],
        ]);

        register_rest_route(Routes::NAMESPACE, '/review/validate', [
            'methods' => 'POST',
            'callback' => [$this, 'validate_reviewer_session'],
            'permission_callback' => [$this, 'can_validate_reviewer_session'],
        ]);

        register_rest_route(Routes::NAMESPACE, '/review/validate-cookie', [
            'methods' => 'POST',
            'callback' => [$this, 'validate_cookie_session'],
            'permission_callback' => [$this, 'can_validate_cookie_session'],
        ]);

        register_rest_route(Routes::NAMESPACE, '/review/exit', [
            'methods' => 'POST',
            'callback' => [$this, 'exit_reviewer_session'],
            'permission_callback' => [$this, 'can_exit_reviewer_session'],
        ]);

        register_rest_route(Routes::NAMESPACE, '/admin/sessions', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'admin_list_sessions'],
                'permission_callback' => [$this, 'admin_allowed'],
            ],
            [
                'methods' => 'POST',
                'callback' => [$this, 'admin_create_session'],
                'permission_callback' => [$this, 'admin_mutation_allowed'],
            ],
        ]);

        register_rest_route(Routes::NAMESPACE, '/admin/sessions/(?P<id>\d+)/regenerate', [
            'methods' => 'POST',
            'callback' => [$this, 'admin_regenerate_token'],
            'permission_callback' => [$this, 'admin_mutation_allowed'],
        ]);
    }

    public function summary_allowed(WP_REST_Request $request)
    {
        $reviewer = $this->permissions->validate_reviewer_secret((string) $request->get_header('X-Proofment-Reviewer'), (string) $request['current_url']);
        if (is_wp_error($reviewer)) {
            return $reviewer;
        }
        $session_id = (int) $reviewer['session_id'];
        if ($request->has_param('round') && $session_id !== absint($request['round'])) {
            return new WP_Error('wrong_round', 'Open the private invite for this round.', ['status' => 403]);
        }
        $request->set_param('_verified_round', $session_id);
        return true;
    }

    public function round_summary(WP_REST_Request $request)
    {
        $session = $this->repository->get_session((int) $request['_verified_round']);
        if (!$session || !$this->permissions->session_is_active($session)) {
            return new WP_Error('unavailable', 'This round is unavailable.', ['status' => 403]);
        }
        $response = rest_ensure_response(['name' => $session['session_name'], 'pages' => (new RoundSummary())->pages($session)]);
        $this->apply_no_cache_headers($response);
        return $response;
    }

    public function admin_allowed(): bool
    {
        return Capabilities::current_user_can_manage();
    }

    public function admin_mutation_allowed(WP_REST_Request $request): bool
    {
        $nonce = (string) ($request->get_header('x_wp_nonce') ?: $request->get_header('X-WP-Nonce'));

        return $this->admin_allowed() && '' !== $nonce && (bool) wp_verify_nonce($nonce, 'wp_rest');
    }

    public function can_exchange_review_token(WP_REST_Request $request): bool
    {
        return true;
    }

    public function can_check_invite_state(WP_REST_Request $request): bool
    {
        return true;
    }

    public function can_bootstrap_invite(WP_REST_Request $request): bool
    {
        return true;
    }

    public function can_validate_reviewer_session(WP_REST_Request $request)
    {
        $reviewer = $this->permissions->validate_reviewer_secret(
            (string) $request->get_param('reviewer_secret'),
            (string) $request->get_param('current_url')
        );

        return is_wp_error($reviewer) ? $reviewer : true;
    }

    public function can_validate_cookie_session(WP_REST_Request $request): bool
    {
        return true;
    }

    public function can_exit_reviewer_session(WP_REST_Request $request): bool
    {
        return true;
    }

    public function exchange_token(WP_REST_Request $request)
    {
        $limiter = new RateLimiter();
        $token = (string) $request->get_param('token');
        $url = (string) $request->get_param('current_url');

        if (!$limiter->allow('exchange:' . md5($limiter->client_ip() . ':' . $token . ':' . $this->invite_access_cookie()), 10, 300)) {
            $this->repository->log_activity(null, 'public', null, 'rate_limited', 'review_session', null, 'Rate limit reached during review exchange.');
            return new WP_Error('proofment_website_client_feedback_not_allowed', __('You are not allowed to perform this action.', 'proofment-website-client-feedback'), ['status' => 429]);
        }

        $session = $this->session_from_exchange_request($request);
        if (is_wp_error($session)) {
            return $session;
        }

        if (!$this->permissions->url_allowed($session, $url)) {
            return new WP_Error('proofment_website_client_feedback_invalid_session', __('Invalid or expired review session.', 'proofment-website-client-feedback'), ['status' => 403]);
        }

        $identity = $this->reviewer_identity_from_request($request);
        $name = $identity['name'];
        $email = $identity['email'];
        $settings = $this->settings_for_session($session);

        if ('' === $name) {
            return new WP_Error('proofment_website_client_feedback_identity_required', __('You are not allowed to perform this action.', 'proofment-website-client-feedback'), ['status' => 400]);
        }

        if (!empty($settings['require_reviewer_email']) && '' === $email) {
            return new WP_Error('proofment_website_client_feedback_identity_required', __('You are not allowed to perform this action.', 'proofment-website-client-feedback'), ['status' => 400]);
        }

        $secret = $this->tokens->generate_reviewer_secret();
        $remember = !$identity['is_wp_user'] && !empty($request->get_param('remember'));
        $reviewer_id = $this->repository->create_reviewer_session(
            $session,
            $this->tokens->hash_secret($secret),
            ['name' => $name, 'email' => $email],
            $limiter->client_ip(),
            isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])) : ''
        );

        if (!$reviewer_id) {
            return new WP_Error('save_failed', 'Unable to save changes. Refresh and try again.', ['status' => 409]);
        }
        if ($remember) {
            $this->set_reviewer_cookie($secret, $session);
            $this->set_identity_cookie(['name' => $name, 'email' => $email], $session);
        } else {
            $this->clear_reviewer_cookie();
        }

        $this->clear_invite_access_cookie();

        return rest_ensure_response([
            'reviewer_secret' => $secret,
            'reviewer_session_id' => $reviewer_id,
            'session_id' => (int) $session['session_id'],
            'reviewer_name' => $name,
            'reviewer_email' => $email,
            'identity_type' => $identity['is_wp_user'] ? 'wp_user' : 'guest',
            'settings' => $this->public_settings($settings),
        ]);
    }

    public function invite_state()
    {
        $session = $this->session_from_invite_cookie();

        if (is_wp_error($session)) {
            $this->clear_invite_access_cookie();
            $payload = [
                'has_invite_access' => false,
            ];

            $response = rest_ensure_response($payload);
            $this->apply_no_cache_headers($response);

            return $response;
        }

        $payload = [
            'has_invite_access' => true,
            'session_id' => (int) $session['session_id'],
            'settings' => $this->public_settings($this->settings_for_session($session)),
        ];

        $response = rest_ensure_response($payload);
        $this->apply_no_cache_headers($response);

        return $response;
    }

    public function invite_bootstrap(WP_REST_Request $request)
    {
        $limiter = new RateLimiter();
        $invite_code = Sanitizer::text_field((string) $request->get_param('invite_code'), 32);
        $url = (string) $request->get_param('current_url');

        if (!$limiter->allow('invite-bootstrap:' . md5($limiter->client_ip() . ':' . $invite_code), 20, 300)) {
            $this->repository->log_activity(null, 'public', null, 'rate_limited', 'review_session', null, 'Rate limit reached during invite bootstrap.');
            return new WP_Error('proofment_website_client_feedback_not_allowed', __('You are not allowed to perform this action.', 'proofment-website-client-feedback'), ['status' => 429]);
        }

        $session = $this->permissions->validate_invite_code($invite_code);
        if (is_wp_error($session)) {
            $this->clear_invite_access_cookie();
            return $session;
        }

        if (!$this->permissions->url_allowed($session, $url)) {
            $this->clear_invite_access_cookie();
            return new WP_Error('proofment_website_client_feedback_invalid_session', __('Invalid or expired review session.', 'proofment-website-client-feedback'), ['status' => 403]);
        }

        $this->set_invite_access_cookie((int) $session['session_id'], $session);

        $payload = [
            'has_invite_access' => true,
            'session_id' => (int) $session['session_id'],
            'settings' => $this->public_settings($this->settings_for_session($session)),
        ];

        $response = rest_ensure_response($payload);
        $this->apply_no_cache_headers($response);

        return $response;
    }

    public function validate_cookie_session(WP_REST_Request $request)
    {
        $secret = isset($_COOKIE['proofment_website_client_feedback_reviewer']) ? sanitize_text_field(wp_unslash($_COOKIE['proofment_website_client_feedback_reviewer'])) : '';

        if ('' === $secret) {
            $this->clear_reviewer_cookie();
            return new WP_Error('proofment_website_client_feedback_invalid_session', __('Invalid or expired review session.', 'proofment-website-client-feedback'), ['status' => 403]);
        }

        $url = (string) $request->get_param('current_url');
        $reviewer = $this->permissions->validate_reviewer_secret($secret, $url);

        if (is_wp_error($reviewer)) {
            $this->clear_reviewer_cookie();
            return $reviewer;
        }

        return rest_ensure_response([
            'reviewer_secret' => $secret,
            'reviewer_session_id' => (int) $reviewer['reviewer_session_id'],
            'session_id' => (int) $reviewer['session_id'],
            'reviewer_name' => $reviewer['reviewer_name'],
            'reviewer_email' => $reviewer['reviewer_email'],
            'identity_type' => is_user_logged_in() ? 'wp_user' : 'guest',
            'normalized_page_url' => Sanitizer::normalize_url($url),
            'settings' => $this->public_settings($this->settings_for_session($reviewer)),
        ]);
    }

    public function validate_reviewer_session(WP_REST_Request $request)
    {
        $secret = (string) $request->get_param('reviewer_secret');
        $url = (string) $request->get_param('current_url');
        $reviewer = $this->permissions->validate_reviewer_secret($secret, $url);

        if (is_wp_error($reviewer)) {
            return $reviewer;
        }

        return rest_ensure_response([
            'reviewer_session_id' => (int) $reviewer['reviewer_session_id'],
            'session_id' => (int) $reviewer['session_id'],
            'reviewer_name' => $reviewer['reviewer_name'],
            'reviewer_email' => $reviewer['reviewer_email'],
            'identity_type' => is_user_logged_in() ? 'wp_user' : 'guest',
            'normalized_page_url' => Sanitizer::normalize_url($url),
            'settings' => $this->public_settings($this->settings_for_session($reviewer)),
        ]);
    }

    public function exit_reviewer_session(WP_REST_Request $request)
    {
        $secret = (string) $request->get_param('reviewer_secret');
        $url = (string) $request->get_param('current_url');
        $reviewer = $this->permissions->validate_reviewer_secret($secret, $url);

        if (!is_wp_error($reviewer)) {
            $this->repository->revoke_reviewer_session((int) $reviewer['reviewer_session_id']);
        }

        $this->clear_reviewer_cookie();
        $this->clear_invite_access_cookie();

        return rest_ensure_response(['exited' => true]);
    }

    public function admin_list_sessions()
    {
        return rest_ensure_response($this->repository->list_sessions());
    }

    public function admin_create_session(WP_REST_Request $request)
    {
        $token = $this->tokens->generate_token();
        $invite_code = $this->repository->generate_unique_invite_code($this->tokens);
        $scope = Sanitizer::enum((string) $request->get_param('scope_type'), ['entire_site', 'url_patterns'], 'entire_site');
        $expires = Sanitizer::text_field((string) $request->get_param('expires_at'), 30);

        $entry = esc_url_raw((string) $request->get_param('entry_url') ?: home_url('/'));
        $entry = $this->permissions->starting_page(['scope_type' => $scope, 'allowed_url_patterns' => wp_json_encode((array) $request->get_param('allowed_url_patterns'))], $entry);
        if ('' === $entry) {
            return new WP_Error('invalid_entry_url', __('Choose a starting page inside the round scope.', 'proofment-website-client-feedback'), ['status' => 400]);
        }

        if (!$request->has_param('expires_at')) {
            $defaults = get_option('proofment_website_client_feedback_settings', []);
            $days = max(1, min(365, (int) ($defaults['default_expiration_days'] ?? 14)));
            $expires = current_datetime()->modify('+' . $days . ' days')->setTime(23, 59, 59)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } elseif ('' !== $expires) {
            $date_only = strlen($expires) === 10;
            $format = $date_only ? 'Y-m-d' : 'Y-m-d H:i:s';
            $date = \DateTimeImmutable::createFromFormat('!' . $format, $expires, $date_only ? wp_timezone() : new \DateTimeZone('UTC'));
            if (!$date || $date->format($format) !== $expires) {
                return new WP_Error('invalid_expiry', 'Enter a valid expiration date.', ['status' => 400]);
            }
            if ($date_only) {
                $date = $date->setTime(23, 59, 59);
            }
            if ($date->getTimestamp() <= time()) {
                return new WP_Error('invalid_expiry', 'Expiration must be in the future.', ['status' => 400]);
            }
            $expires = $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        }
        $data = [
            'session_name' => Sanitizer::text_field((string) $request->get_param('session_name')),
            'scope_type' => $scope,
            'allowed_post_ids' => [],
            'allowed_url_patterns' => array_filter(array_map(static fn($v) => Sanitizer::text_field((string) $v, 191), (array) $request->get_param('allowed_url_patterns'))),
            'expires_at' => $expires ?: null,
            'entry_url' => $entry,
            'settings' => [],
        ];

        $pages = RoundSummary::checklist(['scope_type' => $scope, 'allowed_url_patterns' => wp_json_encode($data['allowed_url_patterns'])], (array) $request->get_param('planned_pages'));
        if (is_wp_error($pages)) {
            return $pages;
        }
        $data['settings']['planned_pages'] = $pages;
        if ('' === $data['session_name']) {
            return new WP_Error('proofment_website_client_feedback_missing_name', __('A session name is required.', 'proofment-website-client-feedback'), ['status' => 400]);
        }

        $id = $this->repository->create_session($data, $this->tokens->hash_secret($token), $invite_code);

        if (!$id) {
            return new WP_Error('save_failed', 'Unable to save changes. Refresh and try again.', ['status' => 409]);
        }
        return rest_ensure_response([
            'session_id' => $id,
            'review_url' => $this->invite_url_for($invite_code, [
                'scope_type' => $scope,
                'entry_url' => $entry,
                'allowed_post_ids' => wp_json_encode([]),
                'allowed_url_patterns' => wp_json_encode($data['allowed_url_patterns']),
            ]),
            'warning' => __('Copy this private invite link now. For security, Proofment will not show this exact code again.', 'proofment-website-client-feedback'),
        ]);
    }

    public function admin_regenerate_token(WP_REST_Request $request)
    {
        $session_id = absint($request['id']);
        $token = $this->tokens->generate_token();
        $invite_code = $this->repository->generate_unique_invite_code($this->tokens);

        if (!$this->repository->get_session($session_id)) {
            return new WP_Error('proofment_website_client_feedback_not_found', __('Review session not found.', 'proofment-website-client-feedback'), ['status' => 404]);
        }

        if (!$this->repository->regenerate_session_token($session_id, $this->tokens->hash_secret($token), $invite_code)) {
            return new WP_Error('invalid_round', 'Check the starting page before regenerating the link.', ['status' => 400]);
        }

        return rest_ensure_response([
            'session_id' => $session_id,
            'review_url' => $this->invite_url_for($invite_code, $this->repository->get_session($session_id) ?: []),
            'warning' => __('Copy this private invite link now. For security, Proofment will not show this exact code again.', 'proofment-website-client-feedback'),
        ]);
    }

    private function settings_for_session(array $session): array
    {
        $defaults = get_option('proofment_website_client_feedback_settings', []);
        $session_settings = json_decode((string) ($session['settings_json'] ?? ''), true);

        if (!is_array($defaults)) {
            $defaults = [];
        }

        if (!is_array($session_settings)) {
            $session_settings = [];
        }

        return array_merge($defaults, $session_settings);
    }

    private function public_settings(array $settings): array
    {
        return [
            'allow_client_page_approval' => !empty($settings['allow_client_page_approval']),
            'allow_client_resolve_own' => !empty($settings['allow_client_resolve_own']),
            'show_reviewer_emails_to_reviewers' => !empty($settings['show_reviewer_emails_to_reviewers']),
            'toolbar_position' => $settings['toolbar_position'] ?? 'bottom',
        ];
    }

    private function invite_url_for(string $invite_code, array $session): string
    {
        $base = !empty($session['entry_url']) ? esc_url_raw((string) $session['entry_url']) : home_url('/');

        return add_query_arg('proofment', rawurlencode($invite_code), $base);
    }

    private function legacy_review_url_for(string $raw_token, array $session): string
    {
        $base = !empty($session['entry_url']) ? esc_url_raw((string) $session['entry_url']) : home_url('/');

        return add_query_arg('proofment_website_client_feedback_review', rawurlencode($raw_token), $base);
    }

    private function reviewer_identity_from_request(WP_REST_Request $request): array
    {
        if (is_user_logged_in()) {
            $user = wp_get_current_user();

            return [
                'name' => Sanitizer::text_field($user->display_name ?: $user->user_login),
                'email' => Sanitizer::email($user->user_email),
                'is_wp_user' => true,
            ];
        }

        return [
            'name' => Sanitizer::text_field((string) $request->get_param('name')),
            'email' => Sanitizer::email((string) $request->get_param('email')),
            'is_wp_user' => false,
        ];
    }

    private function set_reviewer_cookie(string $secret, array $session): void
    {
        $expires = time() + (7 * DAY_IN_SECONDS);

        if (!empty($session['expires_at'])) {
            $session_expiry = strtotime($session['expires_at']);
            if ($session_expiry) {
                $expires = min($expires, $session_expiry);
            }
        }

        $this->set_cookie_value('proofment_website_client_feedback_reviewer', $secret, $expires, true);
        $this->set_cookie_value('proofment_website_client_feedback_has_reviewer', '1', $expires, false);
    }

    private function set_identity_cookie(array $identity, array $session): void
    {
        $expires = time() + (30 * DAY_IN_SECONDS);

        if (!empty($session['expires_at'])) {
            $session_expiry = strtotime($session['expires_at']);
            if ($session_expiry) {
                $expires = min($expires, $session_expiry);
            }
        }

        $payload = wp_json_encode([
            'name' => Sanitizer::text_field((string) ($identity['name'] ?? ''), 191),
            'email' => Sanitizer::email((string) ($identity['email'] ?? '')),
        ]);

        $this->set_cookie_value('proofment_website_client_feedback_reviewer_identity', base64_encode((string) $payload), $expires, false);
    }

    private function clear_reviewer_cookie(): void
    {
        foreach (['proofment_website_client_feedback_reviewer', 'proofment_website_client_feedback_has_reviewer', 'proofment_website_client_feedback_reviewer_identity'] as $name) {
            foreach (array_unique([$this->cookie_path(), COOKIEPATH ?: '/']) as $path) {
                setcookie($name, '', [
                    'expires' => time() - HOUR_IN_SECONDS,
                    'path' => $path,
                    'domain' => COOKIE_DOMAIN ?: '',
                    'secure' => is_ssl(),
                    'httponly' => 'proofment_website_client_feedback_reviewer' === $name,
                    'samesite' => 'Lax',
                ]);
            }
        }
    }

    private function set_cookie_value(string $name, string $value, int $expires, bool $http_only): void
    {
        foreach (array_unique([$this->cookie_path(), COOKIEPATH ?: '/']) as $path) {
            setcookie($name, $value, [
                'expires' => $expires,
                'path' => $path,
                'domain' => COOKIE_DOMAIN ?: '',
                'secure' => is_ssl(),
                'httponly' => $http_only,
                'samesite' => 'Lax',
            ]);
        }
    }

    private function cookie_path(): string
    {
        return '/';
    }

    private function invite_access_cookie(): string
    {
        return isset($_COOKIE['proofment_website_client_feedback_invite_access']) ? sanitize_text_field(wp_unslash($_COOKIE['proofment_website_client_feedback_invite_access'])) : '';
    }

    private function session_from_invite_cookie()
    {
        $token = $this->invite_access_cookie();
        if ('' === $token) {
            return new WP_Error('proofment_website_client_feedback_invalid_session', __('Invalid or expired review session.', 'proofment-website-client-feedback'), ['status' => 403]);
        }

        return $this->permissions->validate_invite_access_token($token);
    }

    private function session_from_exchange_request(WP_REST_Request $request)
    {
        $invite_session = $this->session_from_invite_cookie();
        if (!is_wp_error($invite_session)) {
            return $invite_session;
        }

        $token = (string) $request->get_param('token');
        $url = (string) $request->get_param('current_url');

        return $this->permissions->validate_raw_token($token, $url);
    }

    private function set_invite_access_cookie(int $session_id, array $session): void
    {
        $expires = time() + HOUR_IN_SECONDS;

        if (!empty($session['expires_at'])) {
            $session_expiry = strtotime((string) $session['expires_at']);
            if ($session_expiry) {
                $expires = min($expires, $session_expiry);
            }
        }

        $token = $this->tokens->create_signed_state([
            'session_id' => $session_id,
            'exp' => $expires,
            'generation' => hash('sha256', $session['token_hash']),
        ], 'proofment_website_client_feedback_invite_access');

        $this->set_cookie_value('proofment_website_client_feedback_invite_access', $token, $expires, true);
        $this->set_cookie_value('proofment_website_client_feedback_has_invite', '1', $expires, false);
    }

    private function clear_invite_access_cookie(): void
    {
        foreach (['proofment_website_client_feedback_invite_access', 'proofment_website_client_feedback_has_invite'] as $name) {
            foreach (array_unique([$this->cookie_path(), COOKIEPATH ?: '/']) as $path) {
                setcookie($name, '', [
                    'expires' => time() - HOUR_IN_SECONDS,
                    'path' => $path,
                    'domain' => COOKIE_DOMAIN ?: '',
                    'secure' => is_ssl(),
                    'httponly' => 'proofment_website_client_feedback_invite_access' === $name,
                    'samesite' => 'Lax',
                ]);
            }
        }
    }

    private function apply_no_cache_headers($response): void
    {
        if (!is_object($response) || !method_exists($response, 'header')) {
            return;
        }

        $response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        $response->header('Pragma', 'no-cache');
        $response->header('Expires', 'Wed, 11 Jan 1984 05:00:00 GMT');
        $response->header('Vary', 'Cookie');
    }

}
