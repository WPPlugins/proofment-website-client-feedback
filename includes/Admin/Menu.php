<?php
/**
 * Admin menu registration.
 *
 * @package ProofmentWebsiteClientFeedback
 */

namespace Herospace\ProofmentWebsiteClientFeedback\Admin;

use Herospace\ProofmentWebsiteClientFeedback\Capabilities;

if (!defined('ABSPATH')) {
    exit;
}

class Menu
{
    private Pages $pages;

    public function __construct()
    {
        $this->pages = new Pages();
    }

    public function register_hooks(): void
    {
        add_action('admin_menu', [$this, 'register_menu']);
        add_action('admin_init', [$this->pages, 'handle_actions']);
        add_action('admin_init', [$this->pages, 'register_settings']);
    }

    public function register_menu(): void
    {
        $capability = Capabilities::MANAGE;

        add_menu_page(
            __('Proofment', 'proofment-website-client-feedback'),
            __('Proofment', 'proofment-website-client-feedback'),
            $capability,
            'proofment-website-client-feedback',
            [$this->pages, 'dashboard'],
            'dashicons-visibility',
            58
        );

        add_submenu_page('proofment-website-client-feedback', __('Dashboard', 'proofment-website-client-feedback'), __('Dashboard', 'proofment-website-client-feedback'), $capability, 'proofment-website-client-feedback', [$this->pages, 'dashboard']);
        add_submenu_page('proofment-website-client-feedback', __('Review Rounds', 'proofment-website-client-feedback'), __('Review Rounds', 'proofment-website-client-feedback'), $capability, 'proofment-website-client-feedback-sessions', [$this->pages, 'sessions']);
        add_submenu_page('proofment-website-client-feedback', __('Comments', 'proofment-website-client-feedback'), __('Comments', 'proofment-website-client-feedback'), $capability, 'proofment-website-client-feedback-comments', [$this->pages, 'comments']);
        add_submenu_page('proofment-website-client-feedback', __('Approvals', 'proofment-website-client-feedback'), __('Approvals', 'proofment-website-client-feedback'), $capability, 'proofment-website-client-feedback-approvals', [$this->pages, 'approvals']);
        add_submenu_page('proofment-website-client-feedback', __('Settings', 'proofment-website-client-feedback'), __('Settings', 'proofment-website-client-feedback'), $capability, 'proofment-website-client-feedback-settings', [$this->pages, 'settings']);
    }
}
