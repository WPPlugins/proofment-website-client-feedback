<?php
/**
 * Privacy integrations.
 *
 * @package ProofmentWebsiteClientFeedback
 */

namespace Herospace\ProofmentWebsiteClientFeedback\Privacy;

use Herospace\ProofmentWebsiteClientFeedback\Database\Schema;

if (!defined('ABSPATH')) {
    exit;
}

class Privacy
{
    public function register_hooks(): void
    {
        add_action('admin_init', [$this, 'add_privacy_policy_content']);
        add_filter('wp_privacy_personal_data_exporters', [$this, 'register_exporter']);
        add_filter('wp_privacy_personal_data_erasers', [$this, 'register_eraser']);
    }

    public function add_privacy_policy_content(): void
    {
        if (!function_exists('wp_add_privacy_policy_content')) {
            return;
        }

        wp_add_privacy_policy_content(
            __('Proofment', 'proofment-website-client-feedback'),
            '<p>' . esc_html__(
                'Proofment may collect reviewer name, reviewer email if provided, comments and replies, browser summary, viewport size, IP hash, user-agent hash or summary, timestamps, and reviewed page URLs while a client review session is active. Proofment does not send this data to Herospace or any third party.',
                'proofment-website-client-feedback'
            ) . '</p>'
        );
    }

    public function register_exporter(array $exporters): array
    {
        $exporters['proofment-website-client-feedback'] = [
            'exporter_friendly_name' => __('Proofment reviewer data', 'proofment-website-client-feedback'),
            'callback' => [$this, 'export_personal_data'],
        ];

        return $exporters;
    }

    public function register_eraser(array $erasers): array
    {
        $erasers['proofment-website-client-feedback'] = [
            'eraser_friendly_name' => __('Proofment reviewer data', 'proofment-website-client-feedback'),
            'callback' => [$this, 'erase_personal_data'],
        ];

        return $erasers;
    }

    public function export_personal_data(string $email_address, int $page = 1): array
    {
        global $wpdb;

        $email = sanitize_email($email_address);
        $items = [];

        if (is_email($email)) {
            $reviewer_table = Schema::table('reviewer_sessions');
            $comment_table = Schema::table('comments');
            $reply_table = Schema::table('replies');

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- ProofmentWebsiteClientFeedback exports its own custom-table reviewer data through WordPress privacy tools.
            $reviewers = $wpdb->get_results($wpdb->prepare("SELECT reviewer_name, reviewer_email, created_at, last_seen_at FROM {$reviewer_table} WHERE reviewer_email = %s LIMIT 100", $email), ARRAY_A);
            foreach ($reviewers as $row) {
                $items[] = [
                    'group_id' => 'proofment-website-client-feedback-reviewer-sessions',
                    'group_label' => __('Proofment reviewer sessions', 'proofment-website-client-feedback'),
                    'item_id' => 'proofment-website-client-feedback-reviewer-' . md5(wp_json_encode($row)),
                    'data' => [
                        ['name' => __('Reviewer name', 'proofment-website-client-feedback'), 'value' => $row['reviewer_name']],
                        ['name' => __('Reviewer email', 'proofment-website-client-feedback'), 'value' => $row['reviewer_email']],
                        ['name' => __('Created', 'proofment-website-client-feedback'), 'value' => $row['created_at']],
                        ['name' => __('Last seen', 'proofment-website-client-feedback'), 'value' => $row['last_seen_at']],
                    ],
                ];
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- ProofmentWebsiteClientFeedback exports its own custom-table reviewer data through WordPress privacy tools.
            $comments = $wpdb->get_results($wpdb->prepare("SELECT page_url, comment_text, created_at FROM {$comment_table} WHERE author_email = %s LIMIT 100", $email), ARRAY_A);
            foreach ($comments as $row) {
                $items[] = [
                    'group_id' => 'proofment-website-client-feedback-comments',
                    'group_label' => __('Proofment comments', 'proofment-website-client-feedback'),
                    'item_id' => 'proofment-website-client-feedback-comment-' . md5(wp_json_encode($row)),
                    'data' => [
                        ['name' => __('Page URL', 'proofment-website-client-feedback'), 'value' => $row['page_url']],
                        ['name' => __('Comment', 'proofment-website-client-feedback'), 'value' => $row['comment_text']],
                        ['name' => __('Created', 'proofment-website-client-feedback'), 'value' => $row['created_at']],
                    ],
                ];
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- ProofmentWebsiteClientFeedback exports its own custom-table reviewer data through WordPress privacy tools.
            $replies = $wpdb->get_results($wpdb->prepare("SELECT reply_text, created_at FROM {$reply_table} WHERE author_email = %s LIMIT 100", $email), ARRAY_A);
            foreach ($replies as $row) {
                $items[] = [
                    'group_id' => 'proofment-website-client-feedback-replies',
                    'group_label' => __('Proofment replies', 'proofment-website-client-feedback'),
                    'item_id' => 'proofment-website-client-feedback-reply-' . md5(wp_json_encode($row)),
                    'data' => [
                        ['name' => __('Reply', 'proofment-website-client-feedback'), 'value' => $row['reply_text']],
                        ['name' => __('Created', 'proofment-website-client-feedback'), 'value' => $row['created_at']],
                    ],
                ];
            }
        }

        return ['data' => $items, 'done' => true];
    }

    public function erase_personal_data(string $email_address, int $page = 1): array
    {
        global $wpdb;

        $email = sanitize_email($email_address);
        $removed = false;

        if (is_email($email)) {
            foreach (['proofment_website_client_feedback_reviewer_sessions' => 'reviewer_email', 'proofment_website_client_feedback_comments' => 'author_email', 'proofment_website_client_feedback_replies' => 'author_email', 'proofment_website_client_feedback_page_approvals' => 'reviewer_email'] as $table => $column) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- ProofmentWebsiteClientFeedback erases personal data from its own custom tables as part of WordPress privacy erasers.
                $updated = $wpdb->update(
                    $wpdb->prefix . $table,
                    [$column => ''],
                    [$column => $email],
                    ['%s'],
                    ['%s']
                );
                $removed = $removed || (bool) $updated;
            }
        }

        return [
            'items_removed' => $removed,
            'items_retained' => false,
            'messages' => [],
            'done' => true,
        ];
    }
}
