<?php
/**
 * Reply REST endpoints.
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

class RepliesController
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
        register_rest_route(Routes::NAMESPACE, '/comments/(?P<id>\d+)/replies', [
            'methods' => 'POST',
            'callback' => [$this, 'create_reply'],
            'permission_callback' => [$this, 'can_create_reviewer_reply'],
        ]);

        register_rest_route(Routes::NAMESPACE, '/admin/comments/(?P<id>\d+)/replies', [
            'methods' => 'POST',
            'callback' => [$this, 'admin_create_reply'],
            'permission_callback' => [$this, 'admin_mutation_allowed'],
        ]);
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

    public function can_create_reviewer_reply(WP_REST_Request $request)
    {
        $reviewer = $this->permissions->validate_reviewer_secret((string) $request->get_param('reviewer_secret'), (string) $request->get_param('current_url'));
        if (is_wp_error($reviewer)) {
            return $reviewer;
        }

        $comment = $this->repository->get_comment(absint($request['id']));
        if (!$comment || (int) ($comment['session_id'] ?? 0) !== (int) ($reviewer['session_id'] ?? 0)) {
            return new WP_Error('proofment_website_client_feedback_not_allowed', __('You are not allowed to perform this action.', 'proofment-website-client-feedback'), ['status' => 403]);
        }

        $current = Sanitizer::normalize_url((string) $request->get_param('current_url'));
        if (!$current || $current !== (string) ($comment['normalized_page_url'] ?? '')) {
            return new WP_Error('proofment_website_client_feedback_not_allowed', __('You are not allowed to perform this action.', 'proofment-website-client-feedback'), ['status' => 403]);
        }

        return true;
    }

    public function create_reply(WP_REST_Request $request)
    {
        $reviewer = $this->permissions->validate_reviewer_secret((string) $request->get_param('reviewer_secret'), (string) $request->get_param('current_url'));
        if (is_wp_error($reviewer)) {
            return $reviewer;
        }

        $comment = $this->repository->get_comment(absint($request['id']));
        if (!$comment || (int) $comment['session_id'] !== (int) $reviewer['session_id']) {
            return new WP_Error('proofment_website_client_feedback_not_allowed', __('You are not allowed to perform this action.', 'proofment-website-client-feedback'), ['status' => 403]);
        }

        $current = Sanitizer::normalize_url((string) $request->get_param('current_url'));
        if (!$current || $current !== (string) ($comment['normalized_page_url'] ?? '')) {
            return new WP_Error('proofment_website_client_feedback_not_allowed', __('You are not allowed to perform this action.', 'proofment-website-client-feedback'), ['status' => 403]);
        }

        $limiter = new RateLimiter();
        if (!$limiter->allow('reply:' . $reviewer['session_id'] . ':' . $reviewer['reviewer_session_id'] . ':' . $limiter->client_ip(), 40, 300)) {
            return new WP_Error('proofment_website_client_feedback_not_allowed', __('You are not allowed to perform this action.', 'proofment-website-client-feedback'), ['status' => 429]);
        }

        $text = Sanitizer::plain_text((string) $request->get_param('reply_text'), 5000);
        if ('' === $text) {
            return new WP_Error('proofment_website_client_feedback_empty_reply', __('Unable to save comment.', 'proofment-website-client-feedback'), ['status' => 400]);
        }

        $id = $this->repository->create_reply([
            'comment_id' => (int) $comment['comment_id'],
            'author_name' => $reviewer['reviewer_name'],
            'author_email' => $reviewer['reviewer_email'],
            'author_type' => 'client',
            'reply_text' => $text,
            'actor_id' => (int) $reviewer['reviewer_session_id'],
        ]);

        if (!$id) {
            return new WP_Error('save_failed', 'Unable to save changes. Refresh and try again.', ['status' => 409]);
        }
        return rest_ensure_response(['reply_id' => $id]);
    }

    public function admin_create_reply(WP_REST_Request $request)
    {
        $comment = $this->repository->get_comment(absint($request['id']));
        if (!$comment) {
            return new WP_Error('proofment_website_client_feedback_not_found', __('Comment not found.', 'proofment-website-client-feedback'), ['status' => 404]);
        }

        $text = Sanitizer::plain_text((string) $request->get_param('reply_text'), 5000);
        if ('' === $text) {
            return new WP_Error('proofment_website_client_feedback_empty_reply', __('Reply text is required.', 'proofment-website-client-feedback'), ['status' => 400]);
        }

        $user = wp_get_current_user();
        $id = $this->repository->create_reply([
            'comment_id' => (int) $comment['comment_id'],
            'author_name' => $user->display_name ?: $user->user_login,
            'author_email' => $user->user_email,
            'author_type' => 'admin',
            'reply_text' => $text,
            'actor_id' => get_current_user_id(),
        ]);

        if (!$id) {
            return new WP_Error('save_failed', 'Unable to save changes. Refresh and try again.', ['status' => 409]);
        }
        return rest_ensure_response(['reply_id' => $id]);
    }
}
