<?php
/**
 * Activation tasks.
 *
 * @package ProofmentWebsiteClientFeedback
 */

namespace Herospace\ProofmentWebsiteClientFeedback;

use Herospace\ProofmentWebsiteClientFeedback\Database\Schema;

if (!defined('ABSPATH')) {
    exit;
}

class Activator
{
    public static function activate(): void
    {
        Schema::create_or_update();
        Capabilities::add();

        if (false === get_option('proofment_website_client_feedback_db_version', false)) {
            add_option('proofment_website_client_feedback_db_version', PROOFMENT_WEBSITE_CLIENT_FEEDBACK_DB_VERSION, '', false);
        } else {
            update_option('proofment_website_client_feedback_db_version', PROOFMENT_WEBSITE_CLIENT_FEEDBACK_DB_VERSION, false);
        }

        if (false === get_option('proofment_website_client_feedback_settings', false)) {
            add_option('proofment_website_client_feedback_settings', self::default_settings(), '', false);
        }
    }

    public static function default_settings(): array
    {
        return [
            'default_expiration_days' => 14,
            'email_notifications' => 1,
            'notification_recipients' => get_option('admin_email'),
            'notify_admin_new_comments' => 1,
            'notify_admin_client_replies' => 1,
            'notify_admin_page_approvals' => 1,
            'notify_reviewer_admin_replies' => 1,
            'notify_reviewer_status_changes' => 1,
            'toolbar_position' => 'bottom',
            'require_reviewer_email' => 0,
            'allow_client_page_approval' => 1,
            'allow_client_resolve_own' => 1,
            'show_reviewer_emails_to_reviewers' => 0,
            'delete_data_on_uninstall' => 0,
            'data_retention_days' => 90,
        ];
    }
}
