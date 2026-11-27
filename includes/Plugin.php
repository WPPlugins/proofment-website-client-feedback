<?php
/**
 * Core plugin coordinator.
 *
 * @package ProofmentWebsiteClientFeedback
 */

namespace Herospace\ProofmentWebsiteClientFeedback;

use Herospace\ProofmentWebsiteClientFeedback\Admin\Assets as AdminAssets;
use Herospace\ProofmentWebsiteClientFeedback\Admin\Menu;
use Herospace\ProofmentWebsiteClientFeedback\Database\Repository;
use Herospace\ProofmentWebsiteClientFeedback\Database\Schema;
use Herospace\ProofmentWebsiteClientFeedback\Email\Notifications;
use Herospace\ProofmentWebsiteClientFeedback\Frontend\Assets as FrontendAssets;
use Herospace\ProofmentWebsiteClientFeedback\Frontend\ReviewLayer;
use Herospace\ProofmentWebsiteClientFeedback\Privacy\Privacy;
use Herospace\ProofmentWebsiteClientFeedback\REST\Routes;
use Herospace\ProofmentWebsiteClientFeedback\Security\TokenService;

if (!defined('ABSPATH')) {
    exit;
}

class Plugin
{
    private static $instance = null;

    public static function instance(): self
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    public function run(): void
    {
        $this->maybe_migrate_database();
        if (get_option('proofment_website_client_feedback_db_version') !== PROOFMENT_WEBSITE_CLIENT_FEEDBACK_DB_VERSION) {
            add_action('admin_notices', static function () {
                echo '<div class="notice notice-error"><p>Proofment database upgrade is pending. Check the database error log and reload.</p></div>';
            });
            return;
        }
        add_action('init', [$this, 'maybe_purge_old_activity']);

        (new Routes())->register_hooks();
        (new Menu())->register_hooks();
        (new AdminAssets())->register_hooks();
        (new FrontendAssets())->register_hooks();
        (new ReviewLayer())->register_hooks();
        (new Privacy())->register_hooks();
        (new Notifications())->register_hooks();
    }

    public function maybe_migrate_database(): void
    {
        $installed = get_option('proofment_website_client_feedback_db_version', '0');

        if (version_compare($installed, PROOFMENT_WEBSITE_CLIENT_FEEDBACK_DB_VERSION, '<')) {
            global $wpdb;
            $lock = 'proofment-' . md5(DB_NAME . $wpdb->prefix);
            if (!(int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 15)', $lock))) {
                return;
            }
            try {
                if (!Schema::create_or_update()) {
                    return;
                }
                (new Repository())->ensure_session_invite_codes(new TokenService());
                update_option('proofment_website_client_feedback_db_version', PROOFMENT_WEBSITE_CLIENT_FEEDBACK_DB_VERSION, false);
            } finally {
                $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            }
        }
    }

    public function maybe_purge_old_activity(): void
    {
        if (get_transient('proofment_website_client_feedback_activity_purged')) {
            return;
        }

        $settings = get_option('proofment_website_client_feedback_settings', []);
        $days = isset($settings['data_retention_days']) ? absint($settings['data_retention_days']) : 90;
        (new Repository())->purge_old_activity($days ?: 90);
        set_transient('proofment_website_client_feedback_activity_purged', 1, DAY_IN_SECONDS);
    }
}
