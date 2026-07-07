<?php
/**
 * ProofmentWebsiteClientFeedback uninstall handler.
 *
 * @package ProofmentWebsiteClientFeedback
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

$proofment_website_client_feedback_settings = get_option('proofment_website_client_feedback_settings', []);

if (empty($proofment_website_client_feedback_settings['delete_data_on_uninstall'])) {
    return;
}

global $wpdb;

$proofment_website_client_feedback_table_suffixes = [
    'activity',
    'page_approvals',
    'replies',
    'comments',
    'reviewer_sessions',
    'sessions',
];

foreach ($proofment_website_client_feedback_table_suffixes as $proofment_website_client_feedback_table_suffix) {
    $proofment_website_client_feedback_table_name = esc_sql($wpdb->prefix . 'proofment_website_client_feedback_' . $proofment_website_client_feedback_table_suffix);
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Uninstall intentionally removes ProofmentWebsiteClientFeedback custom tables when the site owner opts in to data deletion.
    $wpdb->query("DROP TABLE IF EXISTS `{$proofment_website_client_feedback_table_name}`");
}

delete_option('proofment_website_client_feedback_settings');
delete_option('proofment_website_client_feedback_db_version');
delete_transient('proofment_website_client_feedback_activity_purged');
