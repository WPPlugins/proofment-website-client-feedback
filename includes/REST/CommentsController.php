<?php
/**
 * Comment REST endpoints.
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

class CommentsController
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
        register_rest_route(Routes::NAMESPACE, '/comments', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'list_comments'],
                'permission_callback' => [$this, 'can_read_reviewer_comments'],
            ],
            [
                'methods' => 'POST',
                'callback' => [$this, 'create_comment'],
                'permission_callback' => [$this, 'can_create_reviewer_comment'],
            ],
        ]);

        register_rest_route(Routes::NAMESPACE, '/admin/comments', [
            'methods' => 'GET',
            'callback' => [$this, 'admin_list_comments'],
            'permission_callback' => [$this, 'admin_allowed'],
        ]);

        register_rest_route(Routes::NAMESPACE, '/admin/comments/(?P<id>\d+)/status', [
            'methods' => 'POST',
            'callback' => [$this, 'admin_update_status'],
            'permission_callback' => [$this, 'admin_mutation_allowed'],
        ]);

        register_rest_route(Routes::NAMESPACE, '/admin/comments/(?P<id>\d+)/preview', [
            'methods' => 'GET',
            'callback' => [$this, 'admin_preview_comment'],
            'permission_callback' => [$this, 'admin_allowed'],
        ]);

        register_rest_route(Routes::NAMESPACE, '/comments/(?P<id>\d+)/resolve', [
            'methods' => 'POST',
            'callback' => [$this, 'client_resolve_comment'],
            'permission_callback' => [$this, 'can_resolve_reviewer_comment'],
        ]);
    }

    public function admin_allowed(): bool
    {
        return Capabilities::current_user_can_manage();
    }

    public function admin_mutation_allowed(WP_REST_Request $request): bool
    {
        return $this->admin_allowed() && $this->valid_rest_nonce($request);
    }

    public function can_read_reviewer_comments(WP_REST_Request $request)
    {
        return $this->reviewer_permission_result($request);
    }

    public function can_create_reviewer_comment(WP_REST_Request $request)
    {
        return $this->reviewer_permission_result($request);
    }

    public function can_resolve_reviewer_comment(WP_REST_Request $request)
    {
        $reviewer = $this->validate($request);
        if (is_wp_error($reviewer)) {
            return $reviewer;
        }

        $comment = $this->repository->get_comment(absint($request['id']));

        if (!$this->reviewer_can_resolve_comment($reviewer, $comment, $request)) {
            return new WP_Error('proofment_website_client_feedback_not_allowed', __('You are not allowed to perform this action.', 'proofment-website-client-feedback'), ['status' => 403]);
        }

        return true;
    }

    public function list_comments(WP_REST_Request $request)
    {
        $reviewer = $this->validate($request);
        if (is_wp_error($reviewer)) {
            return $reviewer;
        }

        $url = (string) $request->get_param('current_url');
        $normalized = Sanitizer::normalize_url($url);
        $filters = [];
        if ($request->has_param('page')) {
            $filters['page'] = max(1, absint($request['page']));
        }
        $updated_since = $this->sanitize_updated_since((string) $request->get_param('updated_since'));
        if ($updated_since) {
            $filters['updated_since'] = $updated_since;
        }
        $comments = $this->repository->list_comments((int) $reviewer['session_id'], $normalized ?: '', $filters);
        $target_id = absint($request->get_param('include_comment'));
        if ($target_id && !in_array($target_id, array_map('intval', array_column($comments, 'comment_id')), true)) {
            $target = $this->repository->get_comment($target_id);
            if ($target && (int) $target['session_id'] === (int) $reviewer['session_id'] && $target['normalized_page_url'] === $normalized) {
                $comments[] = $target;
            }
        }
        $settings = $this->reviewer_settings($reviewer);
        $show_email = !empty($settings['show_reviewer_emails_to_reviewers']);
        $formatted = $this->format_comments_with_replies($comments, $show_email);
        $approval = $normalized ? $this->repository->get_approval_for_page((int) $reviewer['session_id'], $normalized) : null;
        if ($approval && !$show_email) {
            unset($approval['reviewer_email']);
        }
        $counts = [
            'total' => $normalized ? $this->repository->count_comments_for_page((int) $reviewer['session_id'], $normalized) : count($formatted),
            'open' => $normalized ? $this->repository->count_open_comments_for_page((int) $reviewer['session_id'], $normalized) : count(array_filter($formatted, static fn($comment) => 'resolved' !== ($comment['status'] ?? ''))),
            'resolved' => $normalized ? $this->repository->count_resolved_comments_for_page((int) $reviewer['session_id'], $normalized) : count(array_filter($formatted, static fn($comment) => 'resolved' === ($comment['status'] ?? ''))),
        ];

        if (!empty($request->get_param('sync'))) {
            return rest_ensure_response([
                'comments' => $formatted,
                'approval' => $approval,
                'counts' => $counts,
                'server_time' => current_time('mysql'),
                'partial' => '' !== $updated_since,
            ]);
        }

        return rest_ensure_response([
            'comments' => $formatted,
            'approval' => $approval,
            'counts' => $counts,
        ]);
    }

    public function create_comment(WP_REST_Request $request)
    {
        $reviewer = $this->validate($request);
        if (is_wp_error($reviewer)) {
            return $reviewer;
        }

        $limiter = new RateLimiter();
        $bucket = 'comment:' . $reviewer['session_id'] . ':' . $reviewer['reviewer_session_id'] . ':' . $limiter->client_ip();
        if (!$limiter->allow($bucket, 25, 300)) {
            $this->repository->log_activity((int) $reviewer['session_id'], 'client', (int) $reviewer['reviewer_session_id'], 'rate_limited', 'comment', null, 'Rate limit reached while creating comments.');
            return new WP_Error('proofment_website_client_feedback_not_allowed', __('You are not allowed to perform this action.', 'proofment-website-client-feedback'), ['status' => 429]);
        }

        $url = (string) $request->get_param('page_url');
        $normalized = Sanitizer::normalize_url($url);

        if (!$normalized) {
            return new WP_Error('proofment_website_client_feedback_invalid_url', __('Unable to save comment.', 'proofment-website-client-feedback'), ['status' => 400]);
        }

        if (!$this->request_page_matches($request, $normalized)) {
            return new WP_Error('proofment_website_client_feedback_invalid_url', __('Unable to save comment.', 'proofment-website-client-feedback'), ['status' => 400]);
        }

        $data = [
            'session_id' => (int) $reviewer['session_id'],
            'reviewer_session_id' => (int) $reviewer['reviewer_session_id'],
            'page_url' => esc_url_raw($url),
            'normalized_page_url' => $normalized,
            'post_id' => Sanitizer::resolve_post_id($normalized),
            'dom_selector' => Sanitizer::text_field((string) $request->get_param('dom_selector'), 255),
            'element_label' => Sanitizer::text_field((string) $request->get_param('element_label'), 191),
            'nearest_heading_text' => Sanitizer::text_field((string) $request->get_param('nearest_heading_text'), 191),
            'x_percent' => max(0, min(100, (float) $request->get_param('x_percent'))),
            'y_percent' => max(0, min(100, (float) $request->get_param('y_percent'))),
            'client_x' => (float) $request->get_param('client_x'),
            'client_y' => (float) $request->get_param('client_y'),
            'page_x' => (float) $request->get_param('page_x'),
            'page_y' => (float) $request->get_param('page_y'),
            'scroll_x' => absint($request->get_param('scroll_x')),
            'viewport_width' => absint($request->get_param('viewport_width')),
            'viewport_height' => absint($request->get_param('viewport_height')),
            'document_width' => absint($request->get_param('document_width')),
            'document_height' => absint($request->get_param('document_height')),
            'scroll_y' => absint($request->get_param('scroll_y')),
            'element_rect_json' => wp_json_encode($this->sanitize_element_rect((array) $request->get_param('element_rect'))),
            'element_x_percent' => max(0, min(1, (float) $request->get_param('element_x_percent'))),
            'element_y_percent' => max(0, min(1, (float) $request->get_param('element_y_percent'))),
            'device_type' => Sanitizer::text_field((string) $request->get_param('device_type'), 30),
            'browser_name' => Sanitizer::text_field((string) $request->get_param('browser_name'), 80),
            'browser_version' => Sanitizer::text_field((string) $request->get_param('browser_version'), 80),
            'operating_system' => Sanitizer::text_field((string) $request->get_param('operating_system'), 80),
            'comment_type' => Sanitizer::enum((string) $request->get_param('comment_type'), ['general', 'content', 'design', 'bug', 'question'], 'general'),
            'priority' => Sanitizer::enum((string) $request->get_param('priority'), ['normal', 'high'], 'normal'),
            'author_name' => $reviewer['reviewer_name'],
            'author_email' => $reviewer['reviewer_email'],
            'comment_text' => Sanitizer::plain_text((string) $request->get_param('comment_text'), 5000),
        ];

        if ('' === $data['comment_text']) {
            return new WP_Error('proofment_website_client_feedback_empty_comment', __('Unable to save comment.', 'proofment-website-client-feedback'), ['status' => 400]);
        }

        $id = $this->repository->create_comment($data);
        if (!$id) {
            return new WP_Error('save_failed', __('Unable to save comment.', 'proofment-website-client-feedback'), ['status' => 500]);
        }

        return rest_ensure_response($this->format_comment_with_replies($this->repository->get_comment($id), false));
    }

    public function admin_list_comments(WP_REST_Request $request)
    {
        $session_id = absint($request->get_param('session_id'));
        $filters = [
            'status' => Sanitizer::enum((string) $request->get_param('status'), ['open', 'resolved'], ''),
            'type' => Sanitizer::enum((string) $request->get_param('type'), ['general', 'content', 'design', 'bug', 'question'], ''),
            'priority' => Sanitizer::enum((string) $request->get_param('priority'), ['normal', 'high'], ''),
            'search' => Sanitizer::text_field((string) $request->get_param('s'), 120),
        ];
        $updated_since = $this->sanitize_updated_since((string) $request->get_param('updated_since'));

        if ($updated_since) {
            $filters['updated_since'] = $updated_since;
        }

        if ($request->has_param('page')) {
            $filters['page'] = max(1, absint($request['page']));
        }
        $comments = $session_id > 0
            ? $this->repository->list_comments($session_id, '', $filters)
            : $this->repository->list_all_comments($filters);
        $formatted = $this->format_comments_with_replies($comments, true);
        $counts = $this->repository->comment_counts($session_id, $filters);

        if (!empty($request->get_param('sync'))) {
            return rest_ensure_response([
                'comments' => $formatted,
                'counts' => $counts,
                'server_time' => current_time('mysql'),
                'partial' => '' !== $updated_since,
            ]);
        }

        return rest_ensure_response([
            'comments' => $formatted,
            'counts' => $counts,
        ]);
    }

    public function admin_update_status(WP_REST_Request $request)
    {
        $status = Sanitizer::enum((string) $request->get_param('status'), ['open', 'resolved'], '');

        if ('' === $status) {
            return new WP_Error('proofment_website_client_feedback_invalid_status', __('Invalid status.', 'proofment-website-client-feedback'), ['status' => 400]);
        }

        $updated = $this->repository->update_comment_status(absint($request['id']), $status, 'admin', get_current_user_id());
        if (!$updated) {
            return new WP_Error('proofment_website_client_feedback_update_failed', __('Unable to update comment status.', 'proofment-website-client-feedback'), ['status' => 500]);
        }

        return rest_ensure_response(['updated' => true]);
    }

    public function admin_preview_comment(WP_REST_Request $request)
    {
        $comment = $this->repository->get_comment(absint($request['id']));

        if (!$comment) {
            return new WP_Error('proofment_website_client_feedback_not_found', __('Comment not found.', 'proofment-website-client-feedback'), ['status' => 404]);
        }

        return rest_ensure_response($this->format_comment_with_replies($comment, true));
    }

    public function client_resolve_comment(WP_REST_Request $request)
    {
        $reviewer = $this->validate($request);
        if (is_wp_error($reviewer)) {
            return $reviewer;
        }

        $comment = $this->repository->get_comment(absint($request['id']));
        if (!$this->reviewer_can_resolve_comment($reviewer, $comment, $request)) {
            return new WP_Error('proofment_website_client_feedback_not_allowed', __('You are not allowed to perform this action.', 'proofment-website-client-feedback'), ['status' => 403]);
        }

        $limiter = new RateLimiter();
        if (!$limiter->allow('resolve:' . $reviewer['session_id'] . ':' . $reviewer['reviewer_session_id'] . ':' . $limiter->client_ip(), 40, 300)) {
            return new WP_Error('proofment_website_client_feedback_not_allowed', __('You are not allowed to perform this action.', 'proofment-website-client-feedback'), ['status' => 429]);
        }

        $next_status = $request->get_param('status') ?? ('resolved' === $comment['status'] ? 'open' : 'resolved');
        if (!in_array($next_status, ['open', 'resolved'], true)) {
            return new WP_Error('invalid_status', 'Invalid comment status.', ['status' => 400]);
        }
        if (!$this->repository->update_comment_status((int) $comment['comment_id'], $next_status, 'client', (int) $reviewer['reviewer_session_id'])) {
            return new WP_Error('save_failed', 'Unable to update comment.', ['status' => 500]);
        }
        return rest_ensure_response(['updated' => true]);
    }

    private function reviewer_permission_result(WP_REST_Request $request)
    {
        $reviewer = $this->validate($request);

        return is_wp_error($reviewer) ? $reviewer : true;
    }

    private function reviewer_can_resolve_comment(array $reviewer, ?array $comment, WP_REST_Request $request): bool
    {
        if (!$comment || (int) ($comment['session_id'] ?? 0) !== (int) ($reviewer['session_id'] ?? 0)) {
            return false;
        }

        if ((int) ($comment['reviewer_session_id'] ?? 0) !== (int) ($reviewer['reviewer_session_id'] ?? 0)) {
            return false;
        }

        $settings = $this->reviewer_settings($reviewer);
        if (empty($settings['allow_client_resolve_own'])) {
            return false;
        }

        return $this->request_page_matches($request, (string) ($comment['normalized_page_url'] ?? ''));
    }

    private function validate(WP_REST_Request $request)
    {
        return $this->permissions->validate_reviewer_secret(
            (string) ($request->get_header('X-Proofment-Reviewer') ?: $request->get_param('reviewer_secret')),
            (string) $request->get_param('current_url')
        );
    }

    private function format_comment_with_replies(?array $comment, bool $show_email = false): array
    {
        if (!$comment) {
            return [];
        }

        $comment['replies'] = $this->repository->list_replies((int) $comment['comment_id']);

        if (!$show_email) {
            unset($comment['author_email']);
            foreach ($comment['replies'] as &$reply) {
                unset($reply['author_email']);
            }
            unset($reply);
        }

        return $comment;
    }

    private function format_comments_with_replies(array $comments, bool $show_email = false): array
    {
        $reply_groups = $this->repository->list_replies_for_comments(array_column($comments, 'comment_id'));

        return array_map(function ($comment) use ($reply_groups, $show_email) {
            $comment_id = (int) $comment['comment_id'];
            $comment['replies'] = $reply_groups[$comment_id] ?? [];

            if (!$show_email) {
                unset($comment['author_email']);
                foreach ($comment['replies'] as &$reply) {
                    unset($reply['author_email']);
                }
                unset($reply);
            }

            return $comment;
        }, $comments);
    }

    private function reviewer_settings(array $reviewer): array
    {
        $global = get_option('proofment_website_client_feedback_settings', []);
        $session = json_decode((string) ($reviewer['settings_json'] ?? ''), true);

        return array_merge(is_array($global) ? $global : [], is_array($session) ? $session : []);
    }

    private function request_page_matches(WP_REST_Request $request, string $normalized): bool
    {
        $current = Sanitizer::normalize_url((string) $request->get_param('current_url'));

        return $current && $normalized && $current === $normalized;
    }

    private function sanitize_updated_since(string $value): string
    {
        $value = Sanitizer::text_field($value, 30);

        return preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value) ? $value : '';
    }

    private function valid_rest_nonce(WP_REST_Request $request): bool
    {
        $nonce = (string) ($request->get_header('x_wp_nonce') ?: $request->get_header('X-WP-Nonce'));

        return '' !== $nonce && (bool) wp_verify_nonce($nonce, 'wp_rest');
    }

    private function sanitize_element_rect(array $rect): array
    {
        return [
            'left' => isset($rect['left']) ? (float) $rect['left'] : 0,
            'top' => isset($rect['top']) ? (float) $rect['top'] : 0,
            'width' => isset($rect['width']) ? max(0, (float) $rect['width']) : 0,
            'height' => isset($rect['height']) ? max(0, (float) $rect['height']) : 0,
        ];
    }
}
