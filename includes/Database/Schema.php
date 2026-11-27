<?php
/**
 * Database schema.
 *
 * @package ProofmentWebsiteClientFeedback
 */

namespace Herospace\ProofmentWebsiteClientFeedback\Database;

if (!defined('ABSPATH')) {
    exit;
}

class Schema
{
    public static function table(string $name): string
    {
        global $wpdb;

        return $wpdb->prefix . 'proofment_website_client_feedback_' . $name;
    }

    public static function create_or_update(): bool
    {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset = $wpdb->get_charset_collate();

        $sessions = self::table('sessions');
        $reviewer_sessions = self::table('reviewer_sessions');
        $comments = self::table('comments');
        $replies = self::table('replies');
        $approvals = self::table('page_approvals');
        $activity = self::table('activity');

        // Older versions indexed the entire varchar column. Drop that index before widening it.
        foreach ([$comments, $approvals] as $table) {
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table
                && $wpdb->get_var("SHOW INDEX FROM {$table} WHERE Key_name = 'normalized_page_url'")
                && false === $wpdb->query("ALTER TABLE {$table} DROP INDEX normalized_page_url")) {
                return false;
            }
        }

        dbDelta("CREATE TABLE {$sessions} (
            session_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            session_name varchar(191) NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'active',
            scope_type varchar(30) NOT NULL DEFAULT 'entire_site',
            allowed_post_ids longtext NULL,
            allowed_url_patterns longtext NULL,
            token_hash varchar(128) NOT NULL,
            invite_code varchar(32) NOT NULL DEFAULT '',
            entry_url text NULL,
            created_by_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            expires_at datetime NULL,
            last_used_at datetime NULL,
            token_revoked_at datetime NULL,
            settings_json longtext NULL,
            PRIMARY KEY  (session_id),
            KEY token_hash (token_hash),
            UNIQUE KEY invite_code (invite_code),
            KEY status (status),
            KEY expires_at (expires_at),
            KEY created_at (created_at)
        ) {$charset};");

        dbDelta("CREATE TABLE {$reviewer_sessions} (
            reviewer_session_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            session_id bigint(20) unsigned NOT NULL,
            secret_hash varchar(128) NOT NULL,
            reviewer_name varchar(191) NOT NULL,
            reviewer_email varchar(191) NULL,
            ip_hash varchar(128) NULL,
            user_agent_summary varchar(255) NULL,
            user_agent_hash varchar(128) NULL,
            created_at datetime NOT NULL,
            expires_at datetime NOT NULL,
            last_seen_at datetime NULL,
            revoked_at datetime NULL,
            PRIMARY KEY  (reviewer_session_id),
            KEY session_id (session_id),
            KEY secret_hash (secret_hash),
            KEY expires_at (expires_at),
            KEY revoked_at (revoked_at)
        ) {$charset};");

        dbDelta("CREATE TABLE {$comments} (
            comment_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            session_id bigint(20) unsigned NOT NULL,
            reviewer_session_id bigint(20) unsigned NULL,
            page_url text NOT NULL,
            normalized_page_url text NOT NULL,
            page_hash char(64) NULL,
            post_id bigint(20) unsigned NULL,
            dom_selector varchar(255) NULL,
            element_label varchar(191) NULL,
            nearest_heading_text varchar(191) NULL,
            x_percent decimal(8,4) NOT NULL DEFAULT 0,
            y_percent decimal(8,4) NOT NULL DEFAULT 0,
            client_x decimal(10,2) NULL,
            client_y decimal(10,2) NULL,
            page_x decimal(12,2) NULL,
            page_y decimal(12,2) NULL,
            scroll_x int(10) unsigned NOT NULL DEFAULT 0,
            viewport_width int(10) unsigned NOT NULL DEFAULT 0,
            viewport_height int(10) unsigned NOT NULL DEFAULT 0,
            document_width int(10) unsigned NOT NULL DEFAULT 0,
            document_height int(10) unsigned NOT NULL DEFAULT 0,
            scroll_y int(10) unsigned NOT NULL DEFAULT 0,
            element_rect_json longtext NULL,
            element_x_percent decimal(8,4) NULL,
            element_y_percent decimal(8,4) NULL,
            device_type varchar(30) NULL,
            browser_name varchar(80) NULL,
            browser_version varchar(80) NULL,
            operating_system varchar(80) NULL,
            comment_type varchar(30) NOT NULL DEFAULT 'general',
            priority varchar(20) NOT NULL DEFAULT 'normal',
            status varchar(30) NOT NULL DEFAULT 'open',
            author_name varchar(191) NOT NULL,
            author_email varchar(191) NULL,
            comment_text longtext NOT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            resolved_at datetime NULL,
            resolved_by_user_id bigint(20) unsigned NULL,
            is_internal tinyint(1) NOT NULL DEFAULT 0,
            PRIMARY KEY  (comment_id),
            KEY session_id (session_id),
            KEY reviewer_session_id (reviewer_session_id),
            KEY round_page (session_id,page_hash),
            KEY status (status),
            KEY priority (priority),
            KEY created_at (created_at),
            KEY updated_at (updated_at)
        ) {$charset};");

        dbDelta("CREATE TABLE {$replies} (
            reply_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            comment_id bigint(20) unsigned NOT NULL,
            author_name varchar(191) NOT NULL,
            author_email varchar(191) NULL,
            author_type varchar(20) NOT NULL DEFAULT 'client',
            reply_text longtext NOT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (reply_id),
            KEY comment_id (comment_id),
            KEY author_type (author_type),
            KEY created_at (created_at)
        ) {$charset};");

        dbDelta("CREATE TABLE {$approvals} (
            approval_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            session_id bigint(20) unsigned NOT NULL,
            reviewer_session_id bigint(20) unsigned NULL,
            page_url text NOT NULL,
            normalized_page_url text NOT NULL,
            page_hash char(64) NULL,
            post_id bigint(20) unsigned NULL,
            status varchar(40) NOT NULL DEFAULT 'not_reviewed',
            reviewer_name varchar(191) NOT NULL,
            reviewer_email varchar(191) NULL,
            note longtext NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (approval_id),
            KEY session_id (session_id),
            KEY reviewer_session_id (reviewer_session_id),
            KEY round_page (session_id,page_hash),
            KEY status (status),
            KEY updated_at (updated_at)
        ) {$charset};");

        dbDelta("CREATE TABLE {$activity} (
            activity_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            session_id bigint(20) unsigned NULL,
            actor_type varchar(20) NOT NULL DEFAULT 'system',
            actor_id bigint(20) unsigned NULL,
            activity_type varchar(60) NOT NULL,
            object_type varchar(40) NULL,
            object_id bigint(20) unsigned NULL,
            message varchar(255) NOT NULL,
            context_json longtext NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (activity_id),
            KEY session_id (session_id),
            KEY activity_type (activity_type),
            KEY created_at (created_at)
        ) {$charset};");
        foreach ([$sessions, $reviewer_sessions, $comments, $replies, $approvals, $activity] as $table) {
            $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s', $wpdb->esc_like($table)), ARRAY_A);
            if (!$status || ('InnoDB' !== $status['Engine'] && false === $wpdb->query("ALTER TABLE {$table} ENGINE=InnoDB"))) {
                return false;
            }
        }
        return self::backfill_pages();
    }

    private static function backfill_pages(): bool
    {
        global $wpdb;
        $comments = self::table('comments');
        $approvals = self::table('page_approvals');
        foreach ([$comments => 'comment_id', $approvals => 'approval_id'] as $table => $id) {
            $column = $wpdb->get_row("SHOW COLUMNS FROM {$table} WHERE Field = 'normalized_page_url'", ARRAY_A);
            if (!$column || 'text' !== strtolower($column['Type'])) {
                return false;
            }
            do {
                $rows = $wpdb->get_results("SELECT {$id}, page_url FROM {$table} WHERE page_hash IS NULL ORDER BY {$id} LIMIT 250", ARRAY_A);
                if ($wpdb->last_error) {
                    return false;
                }
                foreach ($rows as $row) {
                    $url = \Herospace\ProofmentWebsiteClientFeedback\Security\Sanitizer::normalize_url($row['page_url']);
                    $values = ['page_hash' => $url ? hash('sha256', $url) : ''];
                    if ($url) {
                        $values['normalized_page_url'] = $url;
                    } elseif ($table === $approvals) {
                        $values['status'] = 'in_review';
                    }
                    if (false === $wpdb->update($table, $values, [$id => $row[$id]])) {
                        return false;
                    }
                }
            } while (count($rows) === 250);
        }

        // Unknown identities keep a distinct key and are excluded from sign-off.
        if (false === $wpdb->query("UPDATE {$approvals} SET page_hash = CONCAT('unknown-', approval_id) WHERE page_hash = ''")
            || false === $wpdb->query("DELETE older FROM {$approvals} older JOIN {$approvals} newer
                ON older.session_id = newer.session_id AND older.page_hash = newer.page_hash
                AND (older.updated_at < newer.updated_at OR (older.updated_at = newer.updated_at AND older.approval_id < newer.approval_id))")
            || false === $wpdb->query("UPDATE {$approvals} a SET status = 'in_review' WHERE status IN ('approved','approved_with_changes')
                AND EXISTS (SELECT 1 FROM {$comments} c WHERE c.session_id = a.session_id AND c.status <> 'resolved'
                AND (c.page_hash = a.page_hash OR c.page_hash = ''))")) {
            return false;
        }
        $index = "SHOW INDEX FROM {$approvals} WHERE Key_name = 'decision_page' AND Non_unique = 0";
        if (!$wpdb->get_var($index) && false === $wpdb->query("ALTER TABLE {$approvals} ADD UNIQUE KEY decision_page (session_id,page_hash)")) {
            return false;
        }
        $columns = $wpdb->get_results($index, ARRAY_A);
        return array_column($columns, 'Column_name') === ['session_id', 'page_hash'];
    }
}
