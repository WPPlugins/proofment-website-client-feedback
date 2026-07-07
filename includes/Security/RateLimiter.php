<?php
/**
 * Lightweight public action rate limiting.
 *
 * @package ProofmentWebsiteClientFeedback
 */

namespace Herospace\ProofmentWebsiteClientFeedback\Security;

if (!defined('ABSPATH')) {
    exit;
}

class RateLimiter
{
    public function allow(string $bucket, int $limit = 30, int $window = 300): bool
    {
        $key = 'proofment_website_client_feedback_rate_' . md5($bucket);
        $count = (int) get_transient($key);

        if ($count >= $limit) {
            return false;
        }

        set_transient($key, $count + 1, $window);

        return true;
    }

    public function client_ip(): string
    {
        $keys = ['REMOTE_ADDR', 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR'];

        foreach ($keys as $key) {
            if (empty($_SERVER[$key])) {
                continue;
            }

            $value = sanitize_text_field(wp_unslash($_SERVER[$key]));
            $parts = explode(',', $value);
            $ip = trim($parts[0]);

            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                return $ip;
            }
        }

        return '';
    }
}
