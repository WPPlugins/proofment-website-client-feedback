<?php
/**
 * Database access layer.
 *
 * @package ProofmentWebsiteClientFeedback
 */

namespace Herospace\ProofmentWebsiteClientFeedback\Database;

use Herospace\ProofmentWebsiteClientFeedback\Security\Sanitizer;
use Herospace\ProofmentWebsiteClientFeedback\Security\TokenService;

if (!defined('ABSPATH')) {
    exit;
}

// This repository intentionally manages ProofmentWebsiteClientFeedback custom tables directly with $wpdb.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
class Repository
{
    public function create_session(array $data, string $token_hash, string $invite_code): int
    {
        global $wpdb;

        $now = current_time('mysql');
        $table = Schema::table('sessions');
        $wpdb->insert(
            $table,
            [
                'session_name' => $data['session_name'],
                'status' => 'active',
                'scope_type' => $data['scope_type'],
                'allowed_post_ids' => wp_json_encode(array_values(array_map('absint', $data['allowed_post_ids'] ?? []))),
                'allowed_url_patterns' => wp_json_encode(array_values($data['allowed_url_patterns'] ?? [])),
                'token_hash' => $token_hash,
                'invite_code' => $invite_code,
                'entry_url' => !empty($data['entry_url']) ? esc_url_raw((string) $data['entry_url']) : null,
                'created_by_user_id' => get_current_user_id(),
                'created_at' => $now,
                'expires_at' => $data['expires_at'] ?: null,
                'settings_json' => wp_json_encode($data['settings'] ?? []),
            ],
            ['%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s']
        );

        $id = (int) $wpdb->insert_id;
        $this->log_activity($id, 'admin', get_current_user_id(), 'session_created', 'session', $id, __('Review session created.', 'proofment-website-client-feedback'));

        return $id;
    }

    public function get_session(int $session_id): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM ' . Schema::table('sessions') . ' WHERE session_id = %d', $session_id),
            ARRAY_A
        );

        return $row ?: null;
    }

    public function get_session_by_token_hash(string $token_hash): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM ' . Schema::table('sessions') . ' WHERE token_hash = %s LIMIT 1', $token_hash),
            ARRAY_A
        );

        return $row ?: null;
    }

    public function get_session_by_invite_code(string $invite_code): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM ' . Schema::table('sessions') . ' WHERE invite_code = %s LIMIT 1', $invite_code),
            ARRAY_A
        );

        return $row ?: null;
    }

    public function list_sessions(): array
    {
        global $wpdb;

        return $wpdb->get_results(
            'SELECT s.*, 
                (SELECT COUNT(*) FROM ' . Schema::table('comments') . ' c WHERE c.session_id = s.session_id AND c.status != "resolved") AS open_comments,
                (SELECT COUNT(*) FROM ' . Schema::table('page_approvals') . ' a WHERE a.session_id = s.session_id AND a.status IN ("approved","approved_with_changes")) AS approved_pages
             FROM ' . Schema::table('sessions') . ' s ORDER BY s.created_at DESC LIMIT 200',
            ARRAY_A
        );
    }

    public function update_session_status(int $session_id, string $status): bool
    {
        global $wpdb;

        $updated = false !== $wpdb->update(
            Schema::table('sessions'),
            ['status' => $status],
            ['session_id' => $session_id],
            ['%s'],
            ['%d']
        );

        if ($updated) {
            $this->log_activity($session_id, 'admin', get_current_user_id(), 'session_' . $status, 'session', $session_id, sprintf('Session marked %s.', $status));
        }

        return $updated;
    }

    public function regenerate_session_token(int $session_id, string $token_hash, string $invite_code): bool
    {
        global $wpdb;

        $updated = false !== $wpdb->update(
            Schema::table('sessions'),
            [
                'token_hash' => $token_hash,
                'invite_code' => $invite_code,
                'status' => 'active',
                'token_revoked_at' => current_time('mysql'),
            ],
            ['session_id' => $session_id],
            ['%s', '%s', '%s', '%s'],
            ['%d']
        );

        if ($updated) {
            $this->revoke_reviewer_sessions($session_id);
            $this->log_activity($session_id, 'admin', get_current_user_id(), 'token_regenerated', 'session', $session_id, __('Private link regenerated.', 'proofment-website-client-feedback'));
        }

        return $updated;
    }

    public function ensure_session_invite_codes(TokenService $tokens): void
    {
        global $wpdb;

        $table = Schema::table('sessions');
        $rows = $wpdb->get_results("SELECT session_id, invite_code, entry_url, scope_type, allowed_url_patterns FROM {$table}", ARRAY_A);

        foreach ($rows as $row) {
            $updates = [];
            $formats = [];

            if (empty($row['invite_code'])) {
                $updates['invite_code'] = $this->generate_unique_invite_code($tokens);
                $formats[] = '%s';
            }

            if (empty($row['entry_url'])) {
                $updates['entry_url'] = $this->default_entry_url_for_session($row);
                $formats[] = '%s';
            }

            if (!$updates) {
                continue;
            }

            $wpdb->update($table, $updates, ['session_id' => (int) $row['session_id']], $formats, ['%d']);
        }
    }

    public function update_session_entry_url(int $session_id, string $entry_url): bool
    {
        global $wpdb;

        return false !== $wpdb->update(
            Schema::table('sessions'),
            ['entry_url' => esc_url_raw($entry_url)],
            ['session_id' => $session_id],
            ['%s'],
            ['%d']
        );
    }

    public function delete_session(int $session_id): bool
    {
        global $wpdb;

        foreach (['activity', 'page_approvals', 'replies', 'comments', 'reviewer_sessions'] as $name) {
            if ('replies' === $name) {
                $comment_ids = $wpdb->get_col($wpdb->prepare('SELECT comment_id FROM ' . Schema::table('comments') . ' WHERE session_id = %d', $session_id));
                if ($comment_ids) {
                    $placeholders = implode(',', array_fill(0, count($comment_ids), '%d'));
                    $sql = 'DELETE FROM ' . Schema::table('replies') . ' WHERE comment_id IN (' . $placeholders . ')';
                    $wpdb->query($wpdb->prepare($sql, ...$comment_ids));
                }
                continue;
            }
            $wpdb->delete(Schema::table($name), ['session_id' => $session_id], ['%d']);
        }

        return false !== $wpdb->delete(Schema::table('sessions'), ['session_id' => $session_id], ['%d']);
    }

    public function create_reviewer_session(array $session, string $secret_hash, array $identity, string $ip, string $ua): int
    {
        global $wpdb;

        $token_service = new TokenService();
        $expires = !empty($session['expires_at']) ? $session['expires_at'] : gmdate('Y-m-d H:i:s', time() + DAY_IN_SECONDS);
        $now = current_time('mysql');

        $wpdb->insert(
            Schema::table('reviewer_sessions'),
            [
                'session_id' => (int) $session['session_id'],
                'secret_hash' => $secret_hash,
                'reviewer_name' => $identity['name'],
                'reviewer_email' => $identity['email'],
                'ip_hash' => $token_service->hash_ip($ip),
                'user_agent_summary' => substr(sanitize_text_field($ua), 0, 255),
                'user_agent_hash' => $ua ? hash_hmac('sha256', $ua, wp_salt('nonce')) : '',
                'created_at' => $now,
                'expires_at' => $expires,
                'last_seen_at' => $now,
            ],
            ['%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s']
        );

        $id = (int) $wpdb->insert_id;
        $this->log_activity((int) $session['session_id'], 'client', $id, 'reviewer_session_created', 'reviewer_session', $id, __('Reviewer session started.', 'proofment-website-client-feedback'));

        return $id;
    }

    public function get_reviewer_session_by_secret(string $secret_hash): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT r.*, s.status AS session_status, s.scope_type, s.allowed_post_ids, s.allowed_url_patterns, s.expires_at AS session_expires_at, s.settings_json
                 FROM ' . Schema::table('reviewer_sessions') . ' r
                 INNER JOIN ' . Schema::table('sessions') . ' s ON s.session_id = r.session_id
                 WHERE r.secret_hash = %s LIMIT 1',
                $secret_hash
            ),
            ARRAY_A
        );

        return $row ?: null;
    }

    public function touch_reviewer_session(int $reviewer_session_id): void
    {
        global $wpdb;

        $wpdb->update(
            Schema::table('reviewer_sessions'),
            ['last_seen_at' => current_time('mysql')],
            ['reviewer_session_id' => $reviewer_session_id],
            ['%s'],
            ['%d']
        );
    }

    public function revoke_reviewer_session(int $reviewer_session_id): void
    {
        global $wpdb;

        $wpdb->update(
            Schema::table('reviewer_sessions'),
            ['revoked_at' => current_time('mysql')],
            ['reviewer_session_id' => $reviewer_session_id],
            ['%s'],
            ['%d']
        );
    }

    public function revoke_reviewer_sessions(int $session_id): void
    {
        global $wpdb;

        $wpdb->query(
            $wpdb->prepare(
                'UPDATE ' . Schema::table('reviewer_sessions') . ' SET revoked_at = %s WHERE session_id = %d AND revoked_at IS NULL',
                current_time('mysql'),
                $session_id
            )
        );
    }

    public function generate_unique_invite_code(TokenService $tokens): string
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $code = $tokens->generate_invite_code();
            if (!$this->get_session_by_invite_code($code)) {
                return $code;
            }
        }

        return $tokens->generate_invite_code(10);
    }

    public function create_comment(array $data): int
    {
        global $wpdb;

        $now = current_time('mysql');
        $wpdb->insert(
            Schema::table('comments'),
            [
                'session_id' => $data['session_id'],
                'reviewer_session_id' => $data['reviewer_session_id'],
                'page_url' => $data['page_url'],
                'normalized_page_url' => $data['normalized_page_url'],
                'post_id' => $data['post_id'],
                'dom_selector' => $data['dom_selector'],
                'element_label' => $data['element_label'],
                'nearest_heading_text' => $data['nearest_heading_text'],
                'x_percent' => $data['x_percent'],
                'y_percent' => $data['y_percent'],
                'client_x' => $data['client_x'],
                'client_y' => $data['client_y'],
                'page_x' => $data['page_x'],
                'page_y' => $data['page_y'],
                'scroll_x' => $data['scroll_x'],
                'viewport_width' => $data['viewport_width'],
                'viewport_height' => $data['viewport_height'],
                'document_width' => $data['document_width'],
                'document_height' => $data['document_height'],
                'scroll_y' => $data['scroll_y'],
                'element_rect_json' => $data['element_rect_json'],
                'element_x_percent' => $data['element_x_percent'],
                'element_y_percent' => $data['element_y_percent'],
                'device_type' => $data['device_type'],
                'browser_name' => $data['browser_name'],
                'browser_version' => $data['browser_version'],
                'operating_system' => $data['operating_system'],
                'comment_type' => $data['comment_type'],
                'priority' => $data['priority'],
                'status' => 'open',
                'author_name' => $data['author_name'],
                'author_email' => $data['author_email'],
                'comment_text' => $data['comment_text'],
                'created_at' => $now,
                'updated_at' => $now,
                'is_internal' => 0,
            ],
            ['%d', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%f', '%f', '%f', '%f', '%f', '%f', '%d', '%d', '%d', '%d', '%d', '%s', '%f', '%f', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d']
        );

        $id = (int) $wpdb->insert_id;
        $this->log_activity($data['session_id'], 'client', $data['reviewer_session_id'], 'comment_created', 'comment', $id, __('Comment created.', 'proofment-website-client-feedback'));
        do_action('proofment_website_client_feedback_after_comment_created', $id, $data);

        return $id;
    }

    public function list_comments(int $session_id, string $normalized_url = '', array $filters = []): array
    {
        return $this->query_comments($session_id, $normalized_url, $filters);
    }

    public function count_open_comments_for_page(int $session_id, string $normalized_url): int
    {
        global $wpdb;

        if ($session_id <= 0 || '' === $normalized_url) {
            return 0;
        }

        return (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM ' . Schema::table('comments') . ' WHERE session_id = %d AND normalized_page_url = %s AND status <> %s',
                $session_id,
                $normalized_url,
                'resolved'
            )
        );
    }

    public function count_resolved_comments_for_page(int $session_id, string $normalized_url): int
    {
        global $wpdb;

        if ($session_id <= 0 || '' === $normalized_url) {
            return 0;
        }

        return (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM ' . Schema::table('comments') . ' WHERE session_id = %d AND normalized_page_url = %s AND status = %s',
                $session_id,
                $normalized_url,
                'resolved'
            )
        );
    }

    public function count_comments_for_page(int $session_id, string $normalized_url): int
    {
        global $wpdb;

        if ($session_id <= 0 || '' === $normalized_url) {
            return 0;
        }

        return (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM ' . Schema::table('comments') . ' WHERE session_id = %d AND normalized_page_url = %s',
                $session_id,
                $normalized_url
            )
        );
    }

    public function list_all_comments(array $filters = []): array
    {
        return $this->query_comments(null, '', $filters);
    }

    public function get_comment(int $comment_id): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM ' . Schema::table('comments') . ' WHERE comment_id = %d', $comment_id),
            ARRAY_A
        );

        return $row ?: null;
    }

    private function query_comments(?int $session_id, string $normalized_url = '', array $filters = []): array
    {
        global $wpdb;

        $where = [];
        $args = [];

        if (null !== $session_id && $session_id > 0) {
            $where[] = 'c.session_id = %d';
            $args[] = $session_id;
        }

        if ('' !== $normalized_url) {
            $where[] = 'c.normalized_page_url = %s';
            $args[] = $normalized_url;
        }

        if (!empty($filters['status'])) {
            $where[] = 'c.status = %s';
            $args[] = $filters['status'];
        }

        if (!empty($filters['type'])) {
            $where[] = 'c.comment_type = %s';
            $args[] = $filters['type'];
        }

        if (!empty($filters['priority'])) {
            $where[] = 'c.priority = %s';
            $args[] = $filters['priority'];
        }

        if (!empty($filters['search'])) {
            $like = '%' . $wpdb->esc_like((string) $filters['search']) . '%';
            $where[] = '(c.comment_text LIKE %s OR c.author_name LIKE %s OR c.normalized_page_url LIKE %s OR c.nearest_heading_text LIKE %s)';
            array_push($args, $like, $like, $like, $like);
        }

        if (!empty($filters['updated_since'])) {
            $where[] = 'c.updated_at >= %s';
            $args[] = (string) $filters['updated_since'];
        }

        $sql = 'SELECT c.*, COUNT(r.reply_id) AS reply_count
            FROM ' . Schema::table('comments') . ' c
            LEFT JOIN ' . Schema::table('replies') . ' r ON r.comment_id = c.comment_id';

        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }

        $sql .= ' GROUP BY c.comment_id
            ORDER BY c.updated_at DESC
            LIMIT 300';

        if ($args) {
            return $wpdb->get_results($wpdb->prepare($sql, $args), ARRAY_A);
        }

        return $wpdb->get_results($sql, ARRAY_A);
    }

    public function create_reply(array $data): int
    {
        global $wpdb;

        $now = current_time('mysql');
        $wpdb->insert(
            Schema::table('replies'),
            [
                'comment_id' => $data['comment_id'],
                'author_name' => $data['author_name'],
                'author_email' => $data['author_email'],
                'author_type' => $data['author_type'],
                'reply_text' => $data['reply_text'],
                'created_at' => $now,
                'updated_at' => $now,
            ],
            ['%d', '%s', '%s', '%s', '%s', '%s', '%s']
        );

        $id = (int) $wpdb->insert_id;
        $wpdb->update(Schema::table('comments'), ['updated_at' => $now], ['comment_id' => $data['comment_id']], ['%s'], ['%d']);
        $comment = $this->get_comment($data['comment_id']);
        $this->log_activity((int) ($comment['session_id'] ?? 0), $data['author_type'], (int) ($data['actor_id'] ?? 0), 'reply_created', 'reply', $id, __('Reply created.', 'proofment-website-client-feedback'));
        do_action('proofment_website_client_feedback_after_reply_created', $id, $data);

        return $id;
    }

    public function list_replies(int $comment_id): array
    {
        global $wpdb;

        return $wpdb->get_results(
            $wpdb->prepare('SELECT * FROM ' . Schema::table('replies') . ' WHERE comment_id = %d ORDER BY created_at ASC', $comment_id),
            ARRAY_A
        );
    }

    public function list_replies_for_comments(array $comment_ids): array
    {
        global $wpdb;

        $comment_ids = array_values(array_unique(array_filter(array_map('absint', $comment_ids))));

        if (!$comment_ids) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($comment_ids), '%d'));
        $sql = 'SELECT * FROM ' . Schema::table('replies') . ' WHERE comment_id IN (' . $placeholders . ') ORDER BY created_at ASC';
        $rows = $wpdb->get_results(
            $wpdb->prepare($sql, ...$comment_ids),
            ARRAY_A
        );
        $grouped = [];

        foreach ($rows as $row) {
            $comment_id = (int) $row['comment_id'];
            if (!isset($grouped[$comment_id])) {
                $grouped[$comment_id] = [];
            }
            $grouped[$comment_id][] = $row;
        }

        return $grouped;
    }

    public function update_comment_status(int $comment_id, string $status, string $actor_type = 'admin', int $actor_id = 0): bool
    {
        global $wpdb;

        $data = ['status' => $status, 'updated_at' => current_time('mysql')];
        $formats = ['%s', '%s'];

        if ('resolved' === $status) {
            $data['resolved_at'] = current_time('mysql');
            $data['resolved_by_user_id'] = 'admin' === $actor_type ? $actor_id : 0;
            $formats[] = '%s';
            $formats[] = '%d';
        } elseif ('open' === $status) {
            $data['resolved_at'] = null;
            $data['resolved_by_user_id'] = null;
            $formats[] = '%s';
            $formats[] = '%d';
        }

        $updated = false !== $wpdb->update(Schema::table('comments'), $data, ['comment_id' => $comment_id], $formats, ['%d']);

        if ($updated) {
            $comment = $this->get_comment($comment_id);
            $this->log_activity((int) ($comment['session_id'] ?? 0), $actor_type, $actor_id ?: null, 'status_changed', 'comment', $comment_id, sprintf('Status changed to %s.', $status));
            do_action('proofment_website_client_feedback_after_status_changed', $comment_id, $status, $actor_type, $actor_id);
        }

        return $updated;
    }

    public function upsert_approval(array $data): int
    {
        global $wpdb;

        $table = Schema::table('page_approvals');
        $existing = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT approval_id FROM {$table} WHERE session_id = %d AND normalized_page_url = %s LIMIT 1",
                $data['session_id'],
                $data['normalized_page_url']
            )
        );

        $now = current_time('mysql');
        $row = [
            'session_id' => $data['session_id'],
            'reviewer_session_id' => $data['reviewer_session_id'],
            'page_url' => $data['page_url'],
            'normalized_page_url' => $data['normalized_page_url'],
            'post_id' => $data['post_id'],
            'status' => $data['status'],
            'reviewer_name' => $data['reviewer_name'],
            'reviewer_email' => $data['reviewer_email'],
            'note' => $data['note'],
            'updated_at' => $now,
        ];

        if ($existing) {
            $wpdb->update($table, $row, ['approval_id' => (int) $existing], ['%d', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s'], ['%d']);
            $id = (int) $existing;
        } else {
            $row['created_at'] = $now;
            $wpdb->insert($table, $row, ['%d', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s']);
            $id = (int) $wpdb->insert_id;
        }

        $this->log_activity($data['session_id'], 'client', $data['reviewer_session_id'], 'page_approved', 'approval', $id, __('Page approval updated.', 'proofment-website-client-feedback'));
        do_action('proofment_website_client_feedback_after_page_approved', $id, $data);

        return $id;
    }

    public function get_approval_for_page(int $session_id, string $normalized_url): ?array
    {
        global $wpdb;

        if ($session_id <= 0 || '' === $normalized_url) {
            return null;
        }

        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT * FROM ' . Schema::table('page_approvals') . ' WHERE session_id = %d AND normalized_page_url = %s LIMIT 1',
                $session_id,
                $normalized_url
            ),
            ARRAY_A
        );

        return $row ?: null;
    }

    public function reopen_approval_for_page(int $session_id, string $normalized_url): bool
    {
        global $wpdb;

        if ($session_id <= 0 || '' === $normalized_url) {
            return false;
        }

        return false !== $wpdb->update(
            Schema::table('page_approvals'),
            [
                'status' => 'in_review',
                'updated_at' => current_time('mysql'),
            ],
            [
                'session_id' => $session_id,
                'normalized_page_url' => $normalized_url,
            ],
            ['%s', '%s'],
            ['%d', '%s']
        );
    }

    public function list_approvals(int $session_id = 0): array
    {
        global $wpdb;

        $sql = 'SELECT a.*,
                (SELECT COUNT(*) FROM ' . Schema::table('comments') . ' c WHERE c.session_id = a.session_id AND c.normalized_page_url = a.normalized_page_url) AS total_comments,
                (SELECT COUNT(*) FROM ' . Schema::table('comments') . ' c WHERE c.session_id = a.session_id AND c.normalized_page_url = a.normalized_page_url AND c.status = "resolved") AS resolved_comments
            FROM ' . Schema::table('page_approvals') . ' a';

        if ($session_id > 0) {
            $sql .= $wpdb->prepare(' WHERE a.session_id = %d', $session_id);
        }

        $sql .= ' ORDER BY a.updated_at DESC LIMIT 300';

        return $wpdb->get_results($sql, ARRAY_A);
    }

    public function dashboard_counts(): array
    {
        global $wpdb;

        return [
            'active_sessions' => (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . Schema::table('sessions') . ' WHERE status = "active"'),
            'open_comments' => (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . Schema::table('comments') . ' WHERE status = "open"'),
            'resolved_comments' => (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . Schema::table('comments') . ' WHERE status = "resolved"'),
            'approved_pages' => (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . Schema::table('page_approvals') . ' WHERE status IN ("approved","approved_with_changes")'),
            'needs_work' => (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . Schema::table('page_approvals') . ' WHERE status = "needs_work"'),
        ];
    }

    public function recent_activity(int $limit = 20): array
    {
        global $wpdb;

        return $wpdb->get_results(
            $wpdb->prepare('SELECT * FROM ' . Schema::table('activity') . ' ORDER BY created_at DESC LIMIT %d', $limit),
            ARRAY_A
        );
    }

    public function log_activity(?int $session_id, string $actor_type, ?int $actor_id, string $activity_type, ?string $object_type, ?int $object_id, string $message, array $context = []): void
    {
        global $wpdb;

        unset($context['token'], $context['secret'], $context['raw_token'], $context['reviewer_secret'], $context['ip']);

        $wpdb->insert(
            Schema::table('activity'),
            [
                'session_id' => $session_id ?: null,
                'actor_type' => sanitize_key($actor_type),
                'actor_id' => $actor_id ?: null,
                'activity_type' => sanitize_key($activity_type),
                'object_type' => $object_type ? sanitize_key($object_type) : null,
                'object_id' => $object_id ?: null,
                'message' => Sanitizer::text_field($message, 255),
                'context_json' => $context ? wp_json_encode($context) : null,
                'created_at' => current_time('mysql'),
            ],
            ['%d', '%s', '%d', '%s', '%s', '%d', '%s', '%s', '%s']
        );
    }

    public function purge_old_activity(int $days): void
    {
        global $wpdb;

        $days = max(1, $days);
        $cutoff = gmdate('Y-m-d H:i:s', time() - ($days * DAY_IN_SECONDS));
        $wpdb->query($wpdb->prepare('DELETE FROM ' . Schema::table('activity') . ' WHERE created_at < %s', $cutoff));
    }

    private function default_entry_url_for_session(array $session): string
    {
        $scope = (string) ($session['scope_type'] ?? 'entire_site');

        if ('url_patterns' === $scope) {
            $patterns = json_decode((string) ($session['allowed_url_patterns'] ?? '[]'), true);
            $patterns = is_array($patterns) ? array_values(array_filter($patterns)) : [];
            if (!empty($patterns)) {
                $path = str_replace('*', '', (string) $patterns[0]);
                return home_url('/' . ltrim($path, '/'));
            }
        }

        return home_url('/');
    }
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
