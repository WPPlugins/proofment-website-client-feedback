<?php
/**
 * Approval REST endpoints.
 *
 * @package ProofmentWebsiteClientFeedback
 */

namespace Herospace\ProofmentWebsiteClientFeedback\REST;

use Herospace\ProofmentWebsiteClientFeedback\Capabilities;
use Herospace\ProofmentWebsiteClientFeedback\Database\Repository;
use Herospace\ProofmentWebsiteClientFeedback\Security\PermissionService;
use Herospace\ProofmentWebsiteClientFeedback\Security\RateLimiter;
use Herospace\ProofmentWebsiteClientFeedback\Security\Sanitizer;
use WP_Error;
use WP_REST_Request;

if (!defined('ABSPATH')) {
    exit;
}

class ApprovalsController
{
    private Repository $repository;
    private PermissionService $permissions;

    public function __construct()
    {
        $this->repository = new Repository();
        $this->permissions = new PermissionService();
    }

    public function register(): void
    {
        register_rest_route(Routes::NAMESPACE, '/approvals', [
            'methods' => 'POST',
            'callback' => [$this, 'save_approval'],
            'permission_callback' => [$this, 'can_submit_page_approval'],
        ]);

        register_rest_route(Routes::NAMESPACE, '/admin/approvals', [
            'methods' => 'GET',
            'callback' => [$this, 'admin_list_approvals'],
            'permission_callback' => [$this, 'admin_allowed'],
        ]);
    }

    public function admin_allowed(): bool
    {
        return Capabilities::current_user_can_manage();
    }

    public function can_submit_page_approval(WP_REST_Request $request)
    {
        $reviewer = $this->permissions->validate_reviewer_secret((string) $request->get_param('reviewer_secret'), (string) $request->get_param('current_url'));
        if (is_wp_error($reviewer)) {
            return $reviewer;
        }

        $settings = json_decode((string) ($reviewer['settings_json'] ?? ''), true);
        $global = get_option('proofment_website_client_feedback_settings', []);
        $settings = array_merge(is_array($global) ? $global : [], is_array($settings) ? $settings : []);

        if (empty($settings['allow_client_page_approval'])) {
            return new WP_Error('proofment_website_client_feedback_not_allowed', __('You are not allowed to perform this action.', 'proofment-website-client-feedback'), ['status' => 403]);
        }

        $normalized = Sanitizer::normalize_url((string) $request->get_param('page_url'));
        $current = Sanitizer::normalize_url((string) $request->get_param('current_url'));

        if (!$normalized || !$current || $current !== $normalized) {
            return new WP_Error('proofment_website_client_feedback_not_allowed', __('You are not allowed to perform this action.', 'proofment-website-client-feedback'), ['status' => 403]);
        }

        return true;
    }

    public function save_approval(WP_REST_Request $request)
    {
        $reviewer = $this->permissions->validate_reviewer_secret((string) $request->get_param('reviewer_secret'), (string) $request->get_param('current_url'));
        if (is_wp_error($reviewer)) {
            return $reviewer;
        }

        $settings = json_decode((string) ($reviewer['settings_json'] ?? ''), true);
        $global = get_option('proofment_website_client_feedback_settings', []);
        $settings = array_merge(is_array($global) ? $global : [], is_array($settings) ? $settings : []);

        if (empty($settings['allow_client_page_approval'])) {
            return new WP_Error('proofment_website_client_feedback_not_allowed', __('You are not allowed to perform this action.', 'proofment-website-client-feedback'), ['status' => 403]);
        }

        $url = (string) $request->get_param('page_url');
        $normalized = Sanitizer::normalize_url($url);

        if (!$normalized) {
            return new WP_Error('proofment_website_client_feedback_invalid_url', __('You are not allowed to perform this action.', 'proofment-website-client-feedback'), ['status' => 400]);
        }

        $current = Sanitizer::normalize_url((string) $request->get_param('current_url'));
        if (!$current || $current !== $normalized) {
            return new WP_Error('proofment_website_client_feedback_invalid_url', __('You are not allowed to perform this action.', 'proofment-website-client-feedback'), ['status' => 400]);
        }

        $limiter = new RateLimiter();
        if (!$limiter->allow('approval:' . $reviewer['session_id'] . ':' . $reviewer['reviewer_session_id'] . ':' . $limiter->client_ip(), 15, 300)) {
            return new WP_Error('proofment_website_client_feedback_not_allowed', __('You are not allowed to perform this action.', 'proofment-website-client-feedback'), ['status' => 429]);
        }

        $status = Sanitizer::enum((string) $request->get_param('status'), ['approved', 'approved_with_changes', 'needs_work'], '');
        if ('' === $status) {
            return new WP_Error('proofment_website_client_feedback_invalid_approval', __('You are not allowed to perform this action.', 'proofment-website-client-feedback'), ['status' => 400]);
        }

        if ('needs_work' !== $status && $this->repository->count_open_comments_for_page((int) $reviewer['session_id'], $normalized) > 0) {
            return new WP_Error('proofment_website_client_feedback_comments_open', __('Resolve all open comments before approving this page.', 'proofment-website-client-feedback'), ['status' => 400]);
        }

        $id = $this->repository->upsert_approval([
            'session_id' => (int) $reviewer['session_id'],
            'reviewer_session_id' => (int) $reviewer['reviewer_session_id'],
            'page_url' => Sanitizer::page_url($normalized),
            'normalized_page_url' => $normalized,
            'post_id' => Sanitizer::resolve_post_id($normalized),
            'status' => $status,
            'reviewer_name' => $reviewer['reviewer_name'],
            'reviewer_email' => $reviewer['reviewer_email'],
            'note' => Sanitizer::plain_text((string) $request->get_param('note'), 3000),
        ]);

        if (!$id) {
            return new WP_Error('save_failed', 'Unable to save changes. Refresh and try again.', ['status' => 409]);
        }
        return rest_ensure_response([
            'approval_id' => $id,
            'status' => $status,
            'reviewer_name' => $reviewer['reviewer_name'],
            'normalized_page_url' => $normalized,
        ]);
    }

    public function admin_list_approvals(WP_REST_Request $request)
    {
        return rest_ensure_response($this->repository->list_approvals(absint($request->get_param('session_id'))));
    }
}
