<?php
/**
 * Frontend review request handling.
 *
 * @package ProofmentWebsiteClientFeedback
 */

namespace Herospace\ProofmentWebsiteClientFeedback\Frontend;

if (!defined('ABSPATH')) {
    exit;
}

class ReviewLayer
{
    public function register_hooks(): void
    {
        add_action('template_redirect', [$this, 'maybe_send_no_cache_headers'], 1);
    }

    public function maybe_send_no_cache_headers(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bootstrap query args are used only to disable caching on invite entry requests.
        if (null !== filter_input(INPUT_GET, 'proofment_website_client_feedback_review', FILTER_DEFAULT) || null !== filter_input(INPUT_GET, 'proofment-website-client-feedback', FILTER_DEFAULT)) {
            nocache_headers();
            header('Referrer-Policy: no-referrer');
            header('X-Proofment-Review: bootstrap-present');
        }
    }
}
