<?php
/**
 * Token and secret handling.
 *
 * @package ProofmentWebsiteClientFeedback
 */

namespace Herospace\ProofmentWebsiteClientFeedback\Security;

if (!defined('ABSPATH')) {
    exit;
}

class TokenService
{
    private const INVITE_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';

    public function generate_token(): string
    {
        return bin2hex(random_bytes(32));
    }

    public function generate_invite_code(int $length = 8): string
    {
        $length = max(8, min(16, $length));
        $alphabet = self::INVITE_ALPHABET;
        $max = strlen($alphabet) - 1;
        $value = '';

        for ($i = 0; $i < $length; $i++) {
            $value .= $alphabet[random_int(0, $max)];
        }

        return $value;
    }

    public function generate_reviewer_secret(): string
    {
        return bin2hex(random_bytes(32));
    }

    public function hash_secret(string $secret): string
    {
        return hash_hmac('sha256', $secret, wp_salt('auth'));
    }

    public function hash_ip(string $ip): string
    {
        if ('' === $ip) {
            return '';
        }

        return hash_hmac('sha256', $ip, wp_salt('secure_auth'));
    }

    public function create_signed_state(array $payload, string $context): string
    {
        $json = wp_json_encode($payload);
        if (!is_string($json) || '' === $json) {
            return '';
        }

        $encoded = $this->base64url_encode($json);
        $signature = hash_hmac('sha256', $context . '.' . $encoded, wp_salt('logged_in'));

        return $encoded . '.' . $signature;
    }

    public function parse_signed_state(string $token, string $context): ?array
    {
        $parts = explode('.', $token, 2);

        if (2 !== count($parts) || '' === $parts[0] || '' === $parts[1]) {
            return null;
        }

        $expected = hash_hmac('sha256', $context . '.' . $parts[0], wp_salt('logged_in'));
        if (!hash_equals($expected, $parts[1])) {
            return null;
        }

        $decoded = $this->base64url_decode($parts[0]);
        if ('' === $decoded) {
            return null;
        }

        $payload = json_decode($decoded, true);

        return is_array($payload) ? $payload : null;
    }

    private function base64url_encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function base64url_decode(string $value): string
    {
        $padding = strlen($value) % 4;
        if ($padding > 0) {
            $value .= str_repeat('=', 4 - $padding);
        }

        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return false === $decoded ? '' : $decoded;
    }
}
