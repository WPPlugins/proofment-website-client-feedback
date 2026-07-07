<?php
/**
 * REST route registrar.
 *
 * @package ProofmentWebsiteClientFeedback
 */

namespace Herospace\ProofmentWebsiteClientFeedback\REST;

if (!defined('ABSPATH')) {
    exit;
}

class Routes
{
    public const NAMESPACE = 'proofment-website-client-feedback/v1';

    public function register_hooks(): void
    {
        add_action('rest_api_init', [$this, 'register_routes']);
    }

    public function register_routes(): void
    {
        (new SessionsController())->register();
        (new CommentsController())->register();
        (new RepliesController())->register();
        (new ApprovalsController())->register();
        (new ExportController())->register();
    }
}
