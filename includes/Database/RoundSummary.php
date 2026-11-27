<?php
namespace Herospace\ProofmentWebsiteClientFeedback\Database;

use Herospace\ProofmentWebsiteClientFeedback\Security\PermissionService;
use Herospace\ProofmentWebsiteClientFeedback\Security\Sanitizer;

if (!defined('ABSPATH')) {
    exit;
}

class RoundSummary
{
    public static function checklist(array $session, array $urls)
    {
        $pages = [];
        $permissions = new PermissionService();
        foreach ($urls as $url) {
            if (!is_string($url)) {
                return new \WP_Error('invalid_page', 'Enter one page URL per line.', ['status' => 400]);
            }
            $url = trim($url);
            if ('' === $url) {
                continue;
            }
            $key = Sanitizer::normalize_url($url);
            if (!$key || !$permissions->url_allowed($session, $url)) {
                return new \WP_Error('invalid_page', 'Every checklist page must be inside this round’s scope.', ['status' => 400]);
            }
            $pages[$key] = Sanitizer::page_url($key);
        }
        return array_values($pages);
    }

    public function pages(array $session): array
    {
        global $wpdb;
        $id = (int) $session['session_id'];
        $pages = [];
        $settings = json_decode((string) $session['settings_json'], true);
        foreach ($settings['planned_pages'] ?? [] as $url) {
            $key = Sanitizer::normalize_url($url);
            if ($key) {
                $pages[$key] = $this->empty_page($key);
            }
        }
        $comments = Schema::table('comments');
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT MIN(normalized_page_url) AS page, COUNT(CASE WHEN status <> 'resolved' THEN 1 END) AS open_count,
             COUNT(CASE WHEN status = 'resolved' THEN 1 END) AS resolved_count,
             MIN(CASE WHEN status <> 'resolved' THEN comment_id END) AS thread, MAX(updated_at) AS latest
             FROM {$comments} WHERE session_id = %d AND page_hash <> '' AND is_internal = 0 GROUP BY page_hash", $id
        ), ARRAY_A);
        foreach ($rows as $row) {
            $key = $row['page'];
            $pages[$key] = array_merge($this->empty_page($key), [
                'open' => (int) $row['open_count'], 'resolved' => (int) $row['resolved_count'],
                'status' => (int) $row['open_count'] ? 'in_review' : 'awaiting_review',
                'thread' => (int) $row['thread'], 'updated_at' => $row['latest'],
            ]);
        }
        $approvals = Schema::table('page_approvals');
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT normalized_page_url, status, updated_at FROM {$approvals} WHERE session_id = %d AND page_hash NOT LIKE 'unknown-%%'", $id
        ), ARRAY_A);
        foreach ($rows as $row) {
            $key = $row['normalized_page_url'];
            $page = $pages[$key] ?? $this->empty_page($key);
            if (in_array($row['status'], ['approved', 'approved_with_changes', 'needs_work'], true)) {
                $page['status'] = $page['open'] && 'needs_work' !== $row['status'] ? 'in_review' : $row['status'];
            }
            $page['updated_at'] = max($page['updated_at'], $row['updated_at']);
            $pages[$key] = $page;
        }
        $permissions = new PermissionService();
        return array_values(array_filter($pages, static function ($page) use ($permissions, $session) {
            return $permissions->url_allowed($session, $page['url']);
        }));
    }

    private function empty_page(string $key): array
    {
        return ['page' => $key, 'url' => Sanitizer::page_url($key), 'status' => 'awaiting_review',
            'open' => 0, 'resolved' => 0, 'thread' => 0, 'updated_at' => ''];
    }
}
