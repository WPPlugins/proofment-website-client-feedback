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

    private function personal_records(): array
    {
        return [
            'reviewer_sessions' => ['reviewer_session_id', 'reviewer_email', ['reviewer_name', 'reviewer_email', 'created_at', 'last_seen_at', 'user_agent_summary']],
            'comments' => ['comment_id', 'author_email', ['author_name', 'author_email', 'page_url', 'comment_text', 'created_at']],
            'replies' => ['reply_id', 'author_email', ['author_name', 'author_email', 'reply_text', 'created_at']],
            'page_approvals' => ['approval_id', 'reviewer_email', ['reviewer_name', 'reviewer_email', 'page_url', 'status', 'note', 'updated_at']],
        ];
    }

    public function export_personal_data(string $email_address, int $page = 1): array
    {
        global $wpdb;
        $items = [];
        $done = true;
        if (is_email($email_address)) {
            foreach ($this->personal_records() as $name => [$id, $email, $fields]) {
                $table = Schema::table($name);
                $columns = implode(', ', $fields);
                $rows = $wpdb->get_results($wpdb->prepare(
                    "SELECT {$id}, {$columns} FROM {$table} WHERE {$email} = %s ORDER BY {$id} LIMIT 100 OFFSET %d",
                    $email_address, 100 * (max(1, $page) - 1)
                ), ARRAY_A);
                $done = $done && count($rows) < 100;
                foreach ($rows as $row) {
                    $data = [];
                    foreach ($fields as $field) {
                        $data[] = ['name' => ucfirst(str_replace('_', ' ', $field)), 'value' => (string) $row[$field]];
                    }
                    $items[] = ['group_id' => 'proofment-' . $name, 'group_label' => 'Proofment ' . str_replace('_', ' ', $name),
                        'item_id' => 'proofment-' . $name . '-' . $row[$id], 'data' => $data];
                }
            }
        }
        return ['data' => $items, 'done' => $done];
    }

    public function erase_personal_data(string $email_address, int $page = 1): array
    {
        global $wpdb;
        $removed = false;
        $retained = false;
        $done = true;
        $messages = [];
        if (is_email($email_address)) {
            foreach ($this->personal_records() as $name => [$id, $email, $fields]) {
                $table = Schema::table($name);
                $ids = $wpdb->get_col($wpdb->prepare("SELECT {$id} FROM {$table} WHERE {$email} = %s ORDER BY {$id} LIMIT 100", $email_address));
                $done = $done && count($ids) < 100;
                $values = [$fields[0] => __('Anonymous', 'proofment-website-client-feedback'), $email => ''];
                if ('reviewer_sessions' === $name) {
                    $values += ['ip_hash' => null, 'user_agent_summary' => null, 'user_agent_hash' => null, 'revoked_at' => current_time('mysql')];
                }
                foreach ($ids as $key) {
                    if (false === $wpdb->update($table, $values, [$id => $key, $email => $email_address])) {
                        $messages[] = __('Some records could not be anonymized. Retry the erasure.', 'proofment-website-client-feedback');
                        return ['items_removed' => $removed, 'items_retained' => true, 'messages' => $messages, 'done' => true];
                    }
                    $removed = true;
                    $retained = $retained || 'reviewer_sessions' !== $name;
                }
            }
        }
        if ($retained) {
            $messages[] = __('Anonymized feedback and review decisions were retained.', 'proofment-website-client-feedback');
        }
        return ['items_removed' => $removed, 'items_retained' => $retained, 'messages' => $messages, 'done' => $done];
    }
}
