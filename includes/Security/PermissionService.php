<?php
/**
 * Review access validation.
 *
 * @package ProofmentWebsiteClientFeedback
 */

namespace Herospace\ProofmentWebsiteClientFeedback\Security;

use Herospace\ProofmentWebsiteClientFeedback\Database\Repository;

if (!defined('ABSPATH')) {
    exit;
}

class PermissionService
{
    private Repository $repository;
    private TokenService $tokens;

    public function __construct()
    {
        $this->repository = new Repository();
        $this->tokens = new TokenService();
    }

    public function validate_raw_token(string $raw_token, string $url)
    {
        $raw_token = trim($raw_token);

        if (strlen($raw_token) < 40) {
            return new \WP_Error('proofment_website_client_feedback_invalid_session', __('Invalid or expired review session.', 'proofment-website-client-feedback'), ['status' => 403]);
        }

        $session = $this->repository->get_session_by_token_hash($this->tokens->hash_secret($raw_token));

        if (!$session || !$this->session_is_active($session) || !$this->url_allowed($session, $url)) {
            $this->repository->log_activity(null, 'public', null, 'failed_token_validation', 'session', null, 'Failed review token validation.');
            return new \WP_Error('proofment_website_client_feedback_invalid_session', __('Invalid or expired review session.', 'proofment-website-client-feedback'), ['status' => 403]);
        }

        do_action('proofment_website_client_feedback_review_session_validated', (int) $session['session_id'], $session);

        return $session;
    }

    public function validate_invite_code(string $invite_code)
    {
        $invite_code = Sanitizer::text_field($invite_code, 32);

        if (!preg_match('/^[A-Za-z0-9]{8,16}$/', $invite_code)) {
            return new \WP_Error('proofment_website_client_feedback_invalid_session', __('Invalid or expired review session.', 'proofment-website-client-feedback'), ['status' => 403]);
        }

        $session = $this->repository->get_session_by_invite_code($invite_code);

        if (!$session || !$this->session_is_active($session)) {
            $this->repository->log_activity(null, 'public', null, 'failed_invite_validation', 'session', null, 'Failed invite code validation.');
            return new \WP_Error('proofment_website_client_feedback_invalid_session', __('Invalid or expired review session.', 'proofment-website-client-feedback'), ['status' => 403]);
        }

        do_action('proofment_website_client_feedback_review_session_validated', (int) $session['session_id'], $session);

        return $session;
    }

    public function validate_reviewer_secret(string $secret, string $url)
    {
        $secret = trim($secret);

        if (strlen($secret) < 40) {
            return new \WP_Error('proofment_website_client_feedback_invalid_session', __('Invalid or expired review session.', 'proofment-website-client-feedback'), ['status' => 403]);
        }

        $reviewer = $this->repository->get_reviewer_session_by_secret($this->tokens->hash_secret($secret));

        if (!$reviewer || !$this->reviewer_session_is_active($reviewer) || !$this->url_allowed($reviewer, $url)) {
            return new \WP_Error('proofment_website_client_feedback_invalid_session', __('Invalid or expired review session.', 'proofment-website-client-feedback'), ['status' => 403]);
        }

        $last_seen = !empty($reviewer['last_seen_at']) ? strtotime((string) $reviewer['last_seen_at']) : 0;
        if (!$last_seen || $last_seen < (time() - 5 * MINUTE_IN_SECONDS)) {
            $this->repository->touch_reviewer_session((int) $reviewer['reviewer_session_id']);
        }

        return $reviewer;
    }

    public function validate_invite_access_token(string $token)
    {
        $payload = $this->tokens->parse_signed_state(trim($token), 'proofment_website_client_feedback_invite_access');

        if (!$payload) {
            return new \WP_Error('proofment_website_client_feedback_invalid_session', __('Invalid or expired review session.', 'proofment-website-client-feedback'), ['status' => 403]);
        }

        $session_id = isset($payload['session_id']) ? absint($payload['session_id']) : 0;
        $expires_at = isset($payload['exp']) ? absint($payload['exp']) : 0;

        if ($session_id <= 0 || $expires_at <= time()) {
            return new \WP_Error('proofment_website_client_feedback_invalid_session', __('Invalid or expired review session.', 'proofment-website-client-feedback'), ['status' => 403]);
        }

        $session = $this->repository->get_session($session_id);

        if (!$session || !$this->session_is_active($session) || !hash_equals(hash('sha256', $session['token_hash']), (string) ($payload['generation'] ?? ''))) {
            return new \WP_Error('proofment_website_client_feedback_invalid_session', __('Invalid or expired review session.', 'proofment-website-client-feedback'), ['status' => 403]);
        }

        return $session;
    }

    public function session_is_active(array $session): bool
    {
        if ('active' !== ($session['status'] ?? $session['session_status'] ?? '')) {
            return false;
        }

        if (!empty($session['expires_at']) && strtotime($session['expires_at']) < time()) {
            return false;
        }

        if (!empty($session['session_expires_at']) && strtotime($session['session_expires_at']) < time()) {
            return false;
        }

        return true;
    }

    private function reviewer_session_is_active(array $reviewer): bool
    {
        if (!$this->session_is_active($reviewer)) {
            return false;
        }

        if (!empty($reviewer['revoked_at'])) {
            return false;
        }

        if (!empty($reviewer['expires_at']) && strtotime($reviewer['expires_at']) < time()) {
            return false;
        }

        return true;
    }

    public function starting_page(array $session, string $url): string
    {
        if (false !== strpos($url, '*') || !$this->url_allowed($session, $url)) {
            return '';
        }
        return Sanitizer::page_url(Sanitizer::normalize_url($url));
    }

    public function url_allowed(array $session, string $url): bool
    {
        $normalized = Sanitizer::normalize_url($url);

        if (!$normalized) {
            return false;
        }

        $scope = $session['scope_type'] ?? 'entire_site';

        if ('entire_site' === $scope) {
            return true;
        }

        if ('url_patterns' === $scope) {
            $patterns = json_decode((string) ($session['allowed_url_patterns'] ?? '[]'), true);
            $patterns = is_array($patterns) ? $patterns : [];
            $path = strtok($normalized, '?');

            foreach ($patterns as $pattern) {
                $pattern = trim((string) $pattern);
                if ('' === $pattern) {
                    continue;
                }
                $pattern = '/' . ltrim($pattern, '/');
                $regex = '#^' . str_replace('\*', '.*', preg_quote($pattern, '#')) . '$#';
                if (preg_match($regex, $path)) {
                    return true;
                }
            }
        }

        return false;
    }
}
