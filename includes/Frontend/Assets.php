<?php
/**
 * Frontend asset loading.
 *
 * @package ProofmentWebsiteClientFeedback
 */

namespace Herospace\ProofmentWebsiteClientFeedback\Frontend;

if (!defined('ABSPATH')) {
    exit;
}

class Assets
{
    public function register_hooks(): void
    {
        add_action('wp_enqueue_scripts', [$this, 'enqueue_bootstrap']);
    }

    public function enqueue_bootstrap(): void
    {
        if (is_admin()) {
            return;
        }

        wp_enqueue_script('proofment-website-client-feedback-bootstrap', PROOFMENT_WEBSITE_CLIENT_FEEDBACK_URL . 'assets/frontend/bootstrap.js', [], $this->asset_version('assets/frontend/bootstrap.js'), true);
        wp_localize_script('proofment-website-client-feedback-bootstrap', 'ProofmentWebsiteClientFeedbackBootstrap', [
            'restUrl' => esc_url_raw(rest_url('proofment-website-client-feedback/v1/')),
            'restNonce' => is_user_logged_in() ? wp_create_nonce('wp_rest') : '',
            'hasInviteAccess' => !empty($_COOKIE['proofment_website_client_feedback_has_invite']),
            'hasReviewerCookie' => !empty($_COOKIE['proofment_website_client_feedback_has_reviewer']),
            'reviewScripts' => [
                esc_url_raw($this->asset_url('assets/frontend/proofment-website-client-feedback-review-utils.js')),
                esc_url_raw($this->asset_url('assets/frontend/proofment-website-client-feedback-review-api.js')),
                esc_url_raw($this->asset_url('assets/frontend/proofment-website-client-feedback-review-sync.js')),
                esc_url_raw($this->asset_url('assets/frontend/proofment-website-client-feedback-review-targets.js')),
                esc_url_raw($this->asset_url('assets/frontend/proofment-website-client-feedback-review-layer.js')),
            ],
            'reviewScript' => esc_url_raw($this->asset_url('assets/frontend/proofment-website-client-feedback-review-layer.js')),
            'reviewStyle' => esc_url_raw($this->asset_url('assets/frontend/proofment-website-client-feedback-review-layer.css')),
            'adminPreviewNonce' => current_user_can('proofment_website_client_feedback_manage_reviews') ? wp_create_nonce('wp_rest') : '',
            'currentUser' => is_user_logged_in() ? [
                'isLoggedIn' => true,
                'displayName' => wp_get_current_user()->display_name ?: wp_get_current_user()->user_login,
                'email' => wp_get_current_user()->user_email,
                'canManage' => current_user_can('proofment_website_client_feedback_manage_reviews'),
            ] : [
                'isLoggedIn' => false,
                'displayName' => '',
                'email' => '',
                'canManage' => false,
            ],
            'storageKeys' => [
                'secret' => 'proofment_website_client_feedback_reviewer_secret',
                'reviewerSessionId' => 'proofment_website_client_feedback_reviewer_session_id',
                'activeSessionId' => 'proofment_website_client_feedback_active_session_id',
            ],
        ]);
    }

    private function asset_url(string $relative_path): string
    {
        return add_query_arg('ver', $this->asset_version($relative_path), PROOFMENT_WEBSITE_CLIENT_FEEDBACK_URL . $relative_path);
    }

    private function asset_version(string $relative_path): string
    {
        $base_dir = defined('PROOFMENT_WEBSITE_CLIENT_FEEDBACK_DIR') ? PROOFMENT_WEBSITE_CLIENT_FEEDBACK_DIR : dirname(PROOFMENT_WEBSITE_CLIENT_FEEDBACK_FILE) . '/';
        $path = $base_dir . ltrim($relative_path, '/');

        if (file_exists($path)) {
            return PROOFMENT_WEBSITE_CLIENT_FEEDBACK_VERSION . '-' . (string) filemtime($path);
        }

        return PROOFMENT_WEBSITE_CLIENT_FEEDBACK_VERSION;
    }
}
