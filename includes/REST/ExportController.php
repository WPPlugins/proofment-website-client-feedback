<?php
/**
 * CSV export endpoint.
 *
 * @package ProofmentWebsiteClientFeedback
 */

namespace Herospace\ProofmentWebsiteClientFeedback\REST;

use Herospace\ProofmentWebsiteClientFeedback\Capabilities;
use Herospace\ProofmentWebsiteClientFeedback\Database\Repository;
use Herospace\ProofmentWebsiteClientFeedback\Security\Sanitizer;
use WP_Error;
use WP_REST_Request;

if (!defined('ABSPATH')) {
    exit;
}

class ExportController
{
    private Repository $repository;

    public function __construct()
    {
        $this->repository = new Repository();
    }

    public function register(): void
    {
        register_rest_route(Routes::NAMESPACE, '/admin/export/comments', [
            'methods' => 'GET',
            'callback' => [$this, 'export_comments'],
            'permission_callback' => [$this, 'admin_allowed'],
        ]);
    }

    public function admin_allowed(): bool
    {
        return Capabilities::current_user_can_manage();
    }

    public function export_comments(WP_REST_Request $request)
    {
        $session_id = absint($request->get_param('session_id'));
        $session = $this->repository->get_session($session_id);

        if ($session_id <= 0 || !$session) {
            return new WP_Error('proofment_website_client_feedback_invalid_session', __('Review session not found.', 'proofment-website-client-feedback'), ['status' => 404]);
        }

        $comments = $this->repository->export_comments($session_id);

        $filename = 'proofment-website-client-feedback-comments-' . $session_id . '-' . gmdate('Ymd-His') . '.csv';

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');

        $out = fopen('php://output', 'w');
        fputcsv($out, [
            'Session name',
            'Page URL',
            'Section',
            'Comment',
            'Status',
            'Type',
            'Priority',
            'Author name',
            'Author email',
            'Created date',
            'Updated date',
            'Reply count',
            'Browser',
            'Device',
            'Viewport',
        ]);

        foreach ($comments as $comment) {
            fputcsv($out, array_map([Sanitizer::class, 'csv_cell'], [
                $session['session_name'] ?? '',
                $comment['page_url'] ?? '',
                $comment['nearest_heading_text'] ?: 'Unknown section',
                $comment['comment_text'] ?? '',
                $comment['status'] ?? '',
                $comment['comment_type'] ?? '',
                $comment['priority'] ?? '',
                $comment['author_name'] ?? '',
                $comment['author_email'] ?? '',
                $comment['created_at'] ?? '',
                $comment['updated_at'] ?? '',
                $comment['reply_count'] ?? 0,
                trim(($comment['browser_name'] ?? '') . ' ' . ($comment['browser_version'] ?? '')),
                $comment['device_type'] ?? '',
                ($comment['viewport_width'] ?? '') . 'x' . ($comment['viewport_height'] ?? ''),
            ]));
        }

        exit;
    }
}
