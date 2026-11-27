<?php
/**
 * Validation and sanitization helpers.
 *
 * @package ProofmentWebsiteClientFeedback
 */

namespace Herospace\ProofmentWebsiteClientFeedback\Security;

if (!defined('ABSPATH')) {
    exit;
}

class Sanitizer
{
    public static function enum(string $value, array $allowed, string $default = ''): string
    {
        $value = sanitize_key($value);

        if (in_array($value, $allowed, true)) {
            return $value;
        }

        return $default;
    }

    public static function plain_text(string $value, int $max = 0): string
    {
        $value = sanitize_textarea_field(wp_unslash($value));

        if ($max > 0 && strlen($value) > $max) {
            $value = substr($value, 0, $max);
        }

        return $value;
    }

    public static function text_field(string $value, int $max = 191): string
    {
        $value = sanitize_text_field(wp_unslash($value));

        if ($max > 0 && strlen($value) > $max) {
            $value = substr($value, 0, $max);
        }

        return $value;
    }

    public static function email(string $value): string
    {
        $email = sanitize_email(wp_unslash($value));

        return is_email($email) ? $email : '';
    }

    public static function email_line(string $value, int $max = 191): string
    {
        $value = self::text_field($value, $max);
        $value = str_replace(["\r", "\n"], ' ', $value);

        return trim($value);
    }

    public static function normalize_url(string $url)
    {
        $url = trim(wp_unslash($url));

        if ('' === $url) {
            return false;
        }

        $home = wp_parse_url(home_url('/'));
        $parsed = wp_parse_url($url);

        if (!$parsed || empty($parsed['host'])) {
            if (0 !== strpos($url, '/') || 0 === strpos($url, '//')) {
                return false;
            }
            $url = home_url('/' . ltrim($url, '/'));
            $parsed = wp_parse_url($url);
        }

        if (!$parsed || empty($parsed['host']) || empty($home['host'])) {
            return false;
        }

        if (strtolower($parsed['host']) !== strtolower($home['host']) || ($parsed['scheme'] ?? '') !== $home['scheme']
            || ($parsed['port'] ?? null) !== ($home['port'] ?? null) || isset($parsed['user']) || isset($parsed['pass'])) {
            return false;
        }

        $path = isset($parsed['path']) ? '/' . ltrim($parsed['path'], '/') : '/';
        $path = preg_replace('#/+#', '/', $path);

        if ('/' !== $path) {
            $path = untrailingslashit($path);
        }

        $query = [];
        if (!empty($parsed['query'])) {
            parse_str($parsed['query'], $query);
        }

        $blocked = [
            'proofment_website_client_feedback_review',
            'proofment_comment',
            'proofment_summary',
            'proofment',
            'proofment_website_client_feedback_admin_comment',
            'utm_source',
            'utm_medium',
            'utm_campaign',
            'utm_term',
            'utm_content',
            'gclid',
            'fbclid',
            'msclkid',
        ];

        foreach ($blocked as $key) {
            unset($query[$key]);
        }

        ksort($query);
        $normalized = $path;

        if (!empty($query)) {
            $normalized .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        return $normalized;
    }

    public static function current_url(): string
    {
        $scheme = is_ssl() ? 'https' : 'http';
        $host = isset($_SERVER['HTTP_HOST']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_HOST'])) : wp_parse_url(home_url(), PHP_URL_HOST);
        $request = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '/';

        return esc_url_raw($scheme . '://' . $host . $request);
    }

    public static function page_url(string $key): string
    {
        return preg_replace('#^(https?://[^/]+).*$#i', '$1', home_url('/')) . $key;
    }

    public static function resolve_post_id(string $normalized_url): int
    {
        $full = self::page_url($normalized_url);
        $post_id = url_to_postid($full);

        return $post_id ? (int) $post_id : 0;
    }

    public static function csv_cell($value): string
    {
        $value = (string) $value;
        $value = str_replace(["\0"], '', $value);

        if (preg_match('/^[=\+\-@\t\r]/', $value)) {
            return "'" . $value;
        }

        return $value;
    }
}
