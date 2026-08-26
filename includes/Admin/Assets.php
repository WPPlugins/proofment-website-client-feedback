<?php
/**
 * Admin assets.
 *
 * @package ProofmentWebsiteClientFeedback
 */

namespace Herospace\ProofmentWebsiteClientFeedback\Admin;

use Herospace\ProofmentWebsiteClientFeedback\Capabilities;

if (!defined('ABSPATH')) {
    exit;
}

class Assets
{
    public function register_hooks(): void
    {
        add_action('admin_enqueue_scripts', [$this, 'enqueue']);
    }

    public function enqueue(string $hook): void
    {
        if (false === strpos($hook, 'proofment-website-client-feedback')) {
            return;
        }

        wp_enqueue_style('proofment-website-client-feedback-admin', PROOFMENT_WEBSITE_CLIENT_FEEDBACK_URL . 'assets/admin/admin.css', [], PROOFMENT_WEBSITE_CLIENT_FEEDBACK_VERSION);
        wp_enqueue_script('proofment-website-client-feedback-admin', PROOFMENT_WEBSITE_CLIENT_FEEDBACK_URL . 'assets/admin/admin.js', [], PROOFMENT_WEBSITE_CLIENT_FEEDBACK_VERSION, true);
        wp_localize_script('proofment-website-client-feedback-admin', 'ProofmentWebsiteClientFeedbackAdmin', [
            'restUrl' => esc_url_raw(rest_url('proofment-website-client-feedback/v1/')),
            'restNonce' => wp_create_nonce('wp_rest'),
            'adminUrl' => esc_url_raw(admin_url('admin.php')),
            'canManage' => Capabilities::current_user_can_manage(),
            'commentsPage' => 'proofment-website-client-feedback_page_proofment-website-client-feedback-comments' === $hook,
            'actionNonce' => wp_create_nonce('proofment_website_client_feedback_action'),
            'strings' => [
                'open' => __('Open', 'proofment-website-client-feedback'),
                'resolved' => __('Resolved', 'proofment-website-client-feedback'),
                'reply' => __('Reply', 'proofment-website-client-feedback'),
                'repliesSingular' => __('reply', 'proofment-website-client-feedback'),
                'repliesPlural' => __('replies', 'proofment-website-client-feedback'),
                'viewComment' => __('View comment', 'proofment-website-client-feedback'),
                'resolve' => __('Resolve', 'proofment-website-client-feedback'),
                'reopen' => __('Reopen', 'proofment-website-client-feedback'),
                'replyPlaceholder' => __('Reply to this thread', 'proofment-website-client-feedback'),
                'postReply' => __('Reply', 'proofment-website-client-feedback'),
                'noOpen' => __('No open comments in this view.', 'proofment-website-client-feedback'),
                'noResolved' => __('No resolved comments in this view.', 'proofment-website-client-feedback'),
                'copyLink' => __('Copy link', 'proofment-website-client-feedback'),
                'copySuccess' => __('Copied', 'proofment-website-client-feedback'),
                'copyFailure' => __('Select and copy', 'proofment-website-client-feedback'),
            ],
        ]);
    }
}
