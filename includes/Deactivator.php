<?php
/**
 * Deactivation tasks.
 *
 * @package ProofmentWebsiteClientFeedback
 */

namespace Herospace\ProofmentWebsiteClientFeedback;

if (!defined('ABSPATH')) {
    exit;
}

class Deactivator
{
    public static function deactivate(): void
    {
        // Data is intentionally preserved on deactivation.
    }
}
