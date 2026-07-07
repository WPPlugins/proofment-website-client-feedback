<?php
/**
 * Plugin capabilities.
 *
 * @package ProofmentWebsiteClientFeedback
 */

namespace Herospace\ProofmentWebsiteClientFeedback;

if (!defined('ABSPATH')) {
    exit;
}

class Capabilities
{
    public const MANAGE = 'proofment_website_client_feedback_manage_reviews';

    public static function add(): void
    {
        $roles = ['administrator'];

        foreach ($roles as $role_name) {
            $role = get_role($role_name);
            if ($role) {
                $role->add_cap(self::MANAGE);
            }
        }
    }

    public static function current_user_can_manage(): bool
    {
        return current_user_can(self::MANAGE) || current_user_can('manage_options');
    }
}
