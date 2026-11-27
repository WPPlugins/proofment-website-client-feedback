<?php
/**
 * Plugin Name: Proofment – Website Client Feedback
 * Plugin URI: https://herospace.com/proofment-website-client-feedback/
 * Description: Proofment helps teams collect client comments directly on website pages, manage feedback threads, and approve pages without requiring client logins.
 * Version: 1.1.0
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Author: Herospace
 * Author URI: https://herospace.com/
 * License: GPL-2.0-or-later
 * Text Domain: proofment-website-client-feedback
 * Domain Path: /languages
 *
 * @package ProofmentWebsiteClientFeedback
 */

if (!defined('ABSPATH')) {
    exit;
}

define('PROOFMENT_WEBSITE_CLIENT_FEEDBACK_VERSION', '1.1.0');
define('PROOFMENT_WEBSITE_CLIENT_FEEDBACK_DB_VERSION', '1.2.1');
define('PROOFMENT_WEBSITE_CLIENT_FEEDBACK_FILE', __FILE__);
define('PROOFMENT_WEBSITE_CLIENT_FEEDBACK_DIR', plugin_dir_path(__FILE__));
define('PROOFMENT_WEBSITE_CLIENT_FEEDBACK_URL', plugin_dir_url(__FILE__));

spl_autoload_register(static function ($class) {
    $prefix = 'Herospace\\ProofmentWebsiteClientFeedback\\';

    if (strpos($class, $prefix) !== 0) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $file = PROOFMENT_WEBSITE_CLIENT_FEEDBACK_DIR . 'includes/' . str_replace('\\', '/', $relative) . '.php';

    if (is_readable($file)) {
        require_once $file;
    }
});

register_activation_hook(__FILE__, ['Herospace\\ProofmentWebsiteClientFeedback\\Activator', 'activate']);
register_deactivation_hook(__FILE__, ['Herospace\\ProofmentWebsiteClientFeedback\\Deactivator', 'deactivate']);

add_action('plugins_loaded', static function () {
    Herospace\ProofmentWebsiteClientFeedback\Plugin::instance()->run();
});
