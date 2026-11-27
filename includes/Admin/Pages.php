<?php
/**
 * Admin pages.
 *
 * @package ProofmentWebsiteClientFeedback
 */

namespace Herospace\ProofmentWebsiteClientFeedback\Admin;

use Herospace\ProofmentWebsiteClientFeedback\Activator;
use Herospace\ProofmentWebsiteClientFeedback\Capabilities;
use Herospace\ProofmentWebsiteClientFeedback\Database\Repository;
use Herospace\ProofmentWebsiteClientFeedback\Database\RoundSummary;
use Herospace\ProofmentWebsiteClientFeedback\Security\PermissionService;
use Herospace\ProofmentWebsiteClientFeedback\Email\Notifications;
use Herospace\ProofmentWebsiteClientFeedback\Security\Sanitizer;
use Herospace\ProofmentWebsiteClientFeedback\Security\TokenService;

if (!defined('ABSPATH')) {
    exit;
}

class Pages
{
    private Repository $repository;

    public function __construct()
    {
        $this->repository = new Repository();
    }

    public function register_settings(): void
    {
        register_setting('proofment_website_client_feedback_settings_group', 'proofment_website_client_feedback_settings', [
            'type' => 'array',
            'sanitize_callback' => [$this, 'sanitize_settings'],
            'default' => Activator::default_settings(),
        ]);
    }

    public function sanitize_settings($input): array
    {
        $input = is_array($input) ? $input : [];
        $defaults = Activator::default_settings();

        return [
            'default_expiration_days' => max(1, min(365, absint($input['default_expiration_days'] ?? $defaults['default_expiration_days']))),
            'email_notifications' => empty($input['email_notifications']) ? 0 : 1,
            'notification_recipients' => Sanitizer::text_field((string) ($input['notification_recipients'] ?? $defaults['notification_recipients']), 500),
            'notify_admin_new_comments' => empty($input['notify_admin_new_comments']) ? 0 : 1,
            'notify_admin_client_replies' => empty($input['notify_admin_client_replies']) ? 0 : 1,
            'notify_admin_page_approvals' => empty($input['notify_admin_page_approvals']) ? 0 : 1,
            'notify_reviewer_admin_replies' => empty($input['notify_reviewer_admin_replies']) ? 0 : 1,
            'notify_reviewer_status_changes' => empty($input['notify_reviewer_status_changes']) ? 0 : 1,
            'toolbar_position' => Sanitizer::enum((string) ($input['toolbar_position'] ?? 'bottom'), ['top', 'bottom'], 'bottom'),
            'require_reviewer_email' => empty($input['require_reviewer_email']) ? 0 : 1,
            'allow_client_page_approval' => empty($input['allow_client_page_approval']) ? 0 : 1,
            'allow_client_resolve_own' => empty($input['allow_client_resolve_own']) ? 0 : 1,
            'show_reviewer_emails_to_reviewers' => empty($input['show_reviewer_emails_to_reviewers']) ? 0 : 1,
            'delete_data_on_uninstall' => empty($input['delete_data_on_uninstall']) ? 0 : 1,
            'data_retention_days' => max(1, min(3650, absint($input['data_retention_days'] ?? 90))),
        ];
    }

    private function request_get_raw(string $key): string
    {
        $value = filter_input(INPUT_GET, $key, FILTER_UNSAFE_RAW);

        return is_string($value) ? $value : '';
    }

    private function request_post_raw(string $key): string
    {
        $value = filter_input(INPUT_POST, $key, FILTER_UNSAFE_RAW);

        return is_string($value) ? $value : '';
    }

    private function request_get_int(string $key): int
    {
        return absint($this->request_get_raw($key));
    }

    private function request_post_int(string $key): int
    {
        return absint($this->request_post_raw($key));
    }

    public function handle_actions(): void
    {
        if (!Capabilities::current_user_can_manage()) {
            return;
        }

        $action = sanitize_key($this->request_post_raw('proofment_website_client_feedback_action'));

        if ('' === $action) {
            return;
        }

        check_admin_referer('proofment_website_client_feedback_action', 'proofment_website_client_feedback_nonce');

        if ('save_round' === $action) {
            $this->save_round();
        } elseif ('create_session' === $action) {
            $this->handle_create_session();
        } elseif ('regenerate_token' === $action) {
            $this->handle_regenerate_token();
        } elseif ('disable_session' === $action) {
            if (!$this->repository->update_session_status($this->request_post_int('session_id'), 'disabled')) {
                wp_die('Unable to update review round.', '', ['back_link' => true]);
            }
            $this->redirect('proofment-website-client-feedback-sessions', ['proofment_website_client_feedback_notice' => 'disabled']);
        } elseif ('delete_session' === $action) {
            if (!$this->repository->delete_session($this->request_post_int('session_id'))) {
                wp_die('Unable to update review round.', '', ['back_link' => true]);
            }
            $this->redirect('proofment-website-client-feedback-sessions', ['proofment_website_client_feedback_notice' => 'deleted']);
        } elseif ('update_comment_status' === $action) {
            $status = Sanitizer::enum($this->request_post_raw('status'), ['open', 'resolved'], '');
            if (!$status || !$this->repository->update_comment_status($this->request_post_int('comment_id'), $status, 'admin', get_current_user_id())) {
                wp_die('Unable to update comment.', '', ['back_link' => true]);
            }
            $this->redirect('proofment-website-client-feedback-comments', ['proofment_website_client_feedback_notice' => 'status']);
        } elseif ('admin_reply' === $action) {
            $this->handle_admin_reply();
        } elseif ('send_test_email' === $action) {
            $result = (new Notifications())->send_test_admin_email();
            set_transient('proofment_website_client_feedback_test_email_result_' . get_current_user_id(), $result, 10 * MINUTE_IN_SECONDS);
            $notice = 'test_email_failed';

            if ('notifications_disabled' === ($result['reason'] ?? '')) {
                $notice = 'test_email_disabled';
            } elseif ('no_recipients' === ($result['reason'] ?? '')) {
                $notice = 'test_email_no_recipients';
            } elseif (!empty($result['sent'])) {
                $notice = 'test_email_sent';
            }

            $this->redirect('proofment-website-client-feedback-settings', ['proofment_website_client_feedback_notice' => $notice]);
        }
    }

    public function dashboard(): void
    {
        $this->header(__('Dashboard', 'proofment-website-client-feedback'));
        $counts = $this->repository->dashboard_counts();
        $activity = $this->repository->recent_activity(12);
        ?>
        <div class="proofment-website-client-feedback-grid proofment-website-client-feedback-metrics">
            <?php foreach ($counts as $key => $count) : ?>
                <div class="proofment-website-client-feedback-card">
                    <span><?php echo esc_html($this->label($key)); ?></span>
                    <strong><?php echo esc_html((string) $count); ?></strong>
                </div>
            <?php endforeach; ?>
        </div>
        <div class="proofment-website-client-feedback-panel proofment-website-client-feedback-comments-panel">
            <h2><?php esc_html_e('Recent activity', 'proofment-website-client-feedback'); ?></h2>
            <?php if (!$activity) : ?>
                <p class="proofment-website-client-feedback-empty"><?php esc_html_e('No review activity yet.', 'proofment-website-client-feedback'); ?></p>
            <?php else : ?>
                <ul class="proofment-website-client-feedback-activity">
                    <?php foreach ($activity as $item) : ?>
                        <li>
                            <strong><?php echo esc_html($this->label($item['activity_type'])); ?></strong>
                            <span><?php echo esc_html($item['message']); ?></span>
                            <time><?php echo esc_html($item['created_at']); ?></time>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
        <?php
        $this->footer();
    }

    public function sessions(): void
    {
        $this->header(__('Review Rounds', 'proofment-website-client-feedback'));
        if ($this->request_get_int('round')) {
            $this->summary($this->request_get_int('round'));
            $this->footer();
            return;
        }
        $this->one_time_link_notice();
        $sessions = $this->repository->list_sessions();
        ?>
        <div class="proofment-website-client-feedback-layout">
            <section class="proofment-website-client-feedback-panel proofment-website-client-feedback-panel-wide">
                <h2><?php esc_html_e('Review rounds', 'proofment-website-client-feedback'); ?></h2>
                <?php if (!$sessions) : ?>
                    <p class="proofment-website-client-feedback-empty"><?php esc_html_e('Create your first review round to generate a private client link.', 'proofment-website-client-feedback'); ?></p>
                <?php else : ?>
                    <table class="widefat striped proofment-website-client-feedback-table">
                        <thead><tr>
                            <th><?php esc_html_e('Name', 'proofment-website-client-feedback'); ?></th>
                            <th><?php esc_html_e('Status', 'proofment-website-client-feedback'); ?></th>
                            <th><?php esc_html_e('Scope', 'proofment-website-client-feedback'); ?></th>
                            <th><?php esc_html_e('Expires', 'proofment-website-client-feedback'); ?></th>
                            <th><?php esc_html_e('Open comments', 'proofment-website-client-feedback'); ?></th>
                            <th><?php esc_html_e('Approved pages', 'proofment-website-client-feedback'); ?></th>
                            <th><?php esc_html_e('Actions', 'proofment-website-client-feedback'); ?></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($sessions as $session) : ?>
                            <tr>
                                <td><strong><?php echo esc_html($session['session_name']); ?></strong></td>
                                <td><span class="proofment-website-client-feedback-badge"><?php echo esc_html($this->label('active' === $session['status'] && !empty($session['expires_at']) && strtotime($session['expires_at']) <= time() ? 'expired' : $session['status'])); ?></span></td>
                                <td><?php echo esc_html($this->label($session['scope_type'])); ?></td>
                                <td><?php echo esc_html(!empty($session['expires_at']) ? get_date_from_gmt($session['expires_at']) : __('Never', 'proofment-website-client-feedback')); ?></td>
                                <td><?php echo esc_html((string) $session['open_comments']); ?></td>
                                <td><?php echo esc_html((string) $session['approved_pages']); ?></td>
                                <td class="proofment-website-client-feedback-actions">
                                    <a class="button" href="<?php echo esc_url(add_query_arg('round', (int) $session['session_id'])); ?>">Round summary</a>
                                    <?php $this->action_button('regenerate_token', (int) $session['session_id'], __('Regenerate private link', 'proofment-website-client-feedback')); ?>
                                    <?php $this->action_button('disable_session', (int) $session['session_id'], __('Disable', 'proofment-website-client-feedback')); ?>
                                    <?php $this->action_button('delete_session', (int) $session['session_id'], __('Delete', 'proofment-website-client-feedback'), 'delete'); ?>
                                    <a class="button" href="<?php echo esc_url($this->export_url((int) $session['session_id'])); ?>"><?php esc_html_e('Export CSV', 'proofment-website-client-feedback'); ?></a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </section>
            <aside class="proofment-website-client-feedback-panel">
                <h2><?php esc_html_e('Create review round', 'proofment-website-client-feedback'); ?></h2>
                <p class="proofment-website-client-feedback-form-intro"><?php esc_html_e('Set up a review round for the whole site. Share the generated link from whichever page you want the client to start on.', 'proofment-website-client-feedback'); ?></p>
                <form method="post" class="proofment-website-client-feedback-round-form">
                    <?php wp_nonce_field('proofment_website_client_feedback_action', 'proofment_website_client_feedback_nonce'); ?>
                    <input type="hidden" name="proofment_website_client_feedback_action" value="create_session">
                    <input type="hidden" name="scope_type" value="entire_site">
                    <div class="proofment-website-client-feedback-form-field">
                        <label for="proofment-website-client-feedback-session-name"><?php esc_html_e('Round name', 'proofment-website-client-feedback'); ?></label>
                        <input id="proofment-website-client-feedback-session-name" type="text" name="session_name" required placeholder="<?php esc_attr_e('Homepage review, Client round 2, Pre-launch QA', 'proofment-website-client-feedback'); ?>">
                    </div>
                    <div class="proofment-website-client-feedback-form-field">
                        <label for="proofment-website-client-feedback-expiration-preset"><?php esc_html_e('Link expiration', 'proofment-website-client-feedback'); ?></label>
                        <select id="proofment-website-client-feedback-expiration-preset" name="expiration_preset" data-proofment-website-client-feedback-expiration>
                            <?php $default_days = (int) (get_option('proofment_website_client_feedback_settings', [])['default_expiration_days'] ?? 14); ?>
                            <?php foreach (array_unique([$default_days, 7, 14, 30]) as $days) : ?>
                                <option value="<?php echo esc_attr($days); ?>" <?php selected($default_days, $days); ?>><?php echo esc_html(sprintf(__('%d days', 'proofment-website-client-feedback'), $days)); ?></option>
                            <?php endforeach; ?>
                            <option value="none"><?php esc_html_e('No expiration', 'proofment-website-client-feedback'); ?></option>
                            <option value="custom"><?php esc_html_e('Custom date', 'proofment-website-client-feedback'); ?></option>
                        </select>
                    </div>
                    <div class="proofment-website-client-feedback-form-field" data-proofment-website-client-feedback-custom-date hidden>
                        <label for="proofment-website-client-feedback-custom-expiration"><?php esc_html_e('Custom expiration date', 'proofment-website-client-feedback'); ?></label>
                        <input id="proofment-website-client-feedback-custom-expiration" type="date" name="expires_at">
                    </div>
                    <div class="proofment-website-client-feedback-submit-row">
                        <button class="button button-primary" type="submit"><?php esc_html_e('Generate private link', 'proofment-website-client-feedback'); ?></button>
                    </div>
                    <details class="proofment-website-client-feedback-advanced">
                        <summary><?php esc_html_e('Advanced options', 'proofment-website-client-feedback'); ?></summary>
                        <div class="proofment-website-client-feedback-form-field">
                            <label>Pages to review (one URL per line)<textarea name="planned_pages" rows="3"></textarea></label>
                            <label>Starting page<input type="url" name="entry_url" value="<?php echo esc_url(home_url('/')); ?>"></label>
                            <label for="proofment-website-client-feedback-url-patterns"><?php esc_html_e('URL pattern rules', 'proofment-website-client-feedback'); ?></label>
                            <textarea id="proofment-website-client-feedback-url-patterns" name="allowed_url_patterns" rows="3" placeholder="/services/*"></textarea>
                            <span class="description"><?php esc_html_e('Leave this empty for a whole-site review. Add URL rules only if you need to lock the review round to a smaller area.', 'proofment-website-client-feedback'); ?></span>
                        </div>
                    </details>
                </form>
            </aside>
        </div>
        <?php
        $this->footer();
    }

    public function comments(): void
    {
        $this->header(__('Comments', 'proofment-website-client-feedback'));
        $session_id = $this->request_get_int('session_id');
        $sessions = $this->repository->list_sessions();
        $filters = [
            'status' => '' !== $this->request_get_raw('status')
                ? Sanitizer::enum($this->request_get_raw('status'), ['open', 'resolved'], '')
                : '',
            'type' => Sanitizer::enum($this->request_get_raw('type'), ['general', 'content', 'design', 'bug', 'question'], ''),
            'priority' => Sanitizer::enum($this->request_get_raw('priority'), ['normal', 'high'], ''),
            'search' => Sanitizer::text_field($this->request_get_raw('s'), 120),
        ];
        $filters['page'] = max(1, $this->request_get_int('paged'));
        $counts = $this->repository->comment_counts($session_id, $filters);
        $comments = $session_id > 0
            ? $this->repository->list_comments($session_id, '', $filters)
            : $this->repository->list_all_comments($filters);
        $reply_groups = $this->repository->list_replies_for_comments(array_map('intval', array_column($comments, 'comment_id')));
        $open_comments = array_values(array_filter($comments, static fn($comment) => 'resolved' !== ($comment['status'] ?? 'open')));
        $resolved_comments = array_values(array_filter($comments, static fn($comment) => 'resolved' === ($comment['status'] ?? '')));
        ?>
        <div class="proofment-website-client-feedback-panel">
            <form method="get" class="proofment-website-client-feedback-filter-bar">
                <input type="hidden" name="page" value="proofment-website-client-feedback-comments">
                <label><?php esc_html_e('Session', 'proofment-website-client-feedback'); ?><select name="session_id"><option value="0"><?php esc_html_e('All sessions', 'proofment-website-client-feedback'); ?></option><?php foreach ($sessions as $session) : ?><option value="<?php echo esc_attr((string) $session['session_id']); ?>" <?php selected($session_id, (int) $session['session_id']); ?>><?php echo esc_html($session['session_name']); ?></option><?php endforeach; ?></select></label>
                <label><?php esc_html_e('Search', 'proofment-website-client-feedback'); ?><input type="search" name="s" value="<?php echo esc_attr($filters['search']); ?>"></label>
                <label><?php esc_html_e('Type', 'proofment-website-client-feedback'); ?><select name="type"><option value=""><?php esc_html_e('Any type', 'proofment-website-client-feedback'); ?></option><?php foreach (['general', 'content', 'design', 'bug', 'question'] as $type) : ?><option value="<?php echo esc_attr($type); ?>" <?php selected($filters['type'], $type); ?>><?php echo esc_html($this->label($type)); ?></option><?php endforeach; ?></select></label>
                <label><?php esc_html_e('Priority', 'proofment-website-client-feedback'); ?><select name="priority"><option value=""><?php esc_html_e('Any priority', 'proofment-website-client-feedback'); ?></option><?php foreach (['normal', 'high'] as $priority) : ?><option value="<?php echo esc_attr($priority); ?>" <?php selected($filters['priority'], $priority); ?>><?php echo esc_html($this->label($priority)); ?></option><?php endforeach; ?></select></label>
                <button class="button" type="submit"><?php esc_html_e('Filter', 'proofment-website-client-feedback'); ?></button>
            </form>
            <div
                class="proofment-website-client-feedback-board"
                data-proofment-website-client-feedback-admin-comments
                data-session-id="<?php echo esc_attr((string) $session_id); ?>"
                data-status="<?php echo esc_attr((string) $filters['status']); ?>"
                data-type="<?php echo esc_attr((string) $filters['type']); ?>"
                data-priority="<?php echo esc_attr((string) $filters['priority']); ?>"
                data-search="<?php echo esc_attr((string) $filters['search']); ?>"
                data-last-sync="<?php echo esc_attr(current_time('mysql')); ?>"
            >
                <section class="proofment-website-client-feedback-board-column">
                    <header class="proofment-website-client-feedback-board-header">
                        <h3><?php esc_html_e('Open', 'proofment-website-client-feedback'); ?></h3>
                        <span class="proofment-website-client-feedback-board-count" data-proofment-website-client-feedback-open-count><?php echo esc_html((string) $counts['open']); ?></span>
                    </header>
                    <div class="proofment-website-client-feedback-board-stack" data-proofment-website-client-feedback-open-stack>
                        <?php if (!$open_comments) : ?>
                            <p class="proofment-website-client-feedback-empty"><?php esc_html_e('No open comments in this view.', 'proofment-website-client-feedback'); ?></p>
                        <?php else : ?>
                            <?php foreach ($open_comments as $comment) : ?>
                                <?php $comment_replies = $reply_groups[(int) $comment['comment_id']] ?? []; ?>
                                <?php $this->render_admin_comment_card($comment, $comment_replies); ?>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </section>
                <section class="proofment-website-client-feedback-board-column">
                    <header class="proofment-website-client-feedback-board-header">
                        <h3><?php esc_html_e('Resolved', 'proofment-website-client-feedback'); ?></h3>
                        <span class="proofment-website-client-feedback-board-count" data-proofment-website-client-feedback-resolved-count><?php echo esc_html((string) $counts['resolved']); ?></span>
                    </header>
                    <div class="proofment-website-client-feedback-board-stack" data-proofment-website-client-feedback-resolved-stack>
                        <?php if (!$resolved_comments) : ?>
                            <p class="proofment-website-client-feedback-empty"><?php esc_html_e('No resolved comments in this view.', 'proofment-website-client-feedback'); ?></p>
                        <?php else : ?>
                            <?php foreach ($resolved_comments as $comment) : ?>
                                <?php $comment_replies = $reply_groups[(int) $comment['comment_id']] ?? []; ?>
                                <?php $this->render_admin_comment_card($comment, $comment_replies); ?>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </section>
            </div>
        </div>
        <?php
        echo wp_kses_post(paginate_links([
            'base' => add_query_arg('paged', '%#%'),
            'format' => '',
            'current' => $filters['page'],
            'total' => (int) ceil($counts['total'] / 50),
        ]));
        $this->footer();
    }

    private function render_admin_comment_card(array $comment, array $comment_replies): void
    {
        $reply_count = count($comment_replies);
        if ($reply_count > 0) {
            /* translators: %d: reply count. */
            $reply_label = sprintf(_n('%d Reply', '%d Replies', $reply_count, 'proofment-website-client-feedback'), $reply_count);
        } else {
            $reply_label = __('Reply', 'proofment-website-client-feedback');
        }
        /* translators: %d: comment ID. */
        $comment_number = sprintf(__('Comment #%d', 'proofment-website-client-feedback'), (int) $comment['comment_id']);
        /* translators: %d: reply count. */
        $reply_count_label = sprintf(_n('%d reply', '%d replies', $reply_count, 'proofment-website-client-feedback'), $reply_count);
        ?>
        <article class="proofment-website-client-feedback-comment proofment-website-client-feedback-comment-card-compact">
            <header class="proofment-website-client-feedback-comment-header">
                <div class="proofment-website-client-feedback-comment-title">
                    <span class="proofment-website-client-feedback-comment-number"><?php echo esc_html($comment_number); ?></span>
                    <h4><?php echo esc_html($comment['author_name']); ?></h4>
                </div>
                <div class="proofment-website-client-feedback-comment-badges">
                    <span class="proofment-website-client-feedback-badge"><?php echo esc_html($comment['updated_at']); ?></span>
                    <span class="proofment-website-client-feedback-badge"><?php echo esc_html($reply_count_label); ?></span>
                    <span class="proofment-website-client-feedback-badge"><?php echo esc_html($this->label($comment['priority'])); ?></span>
                    <span class="proofment-website-client-feedback-badge"><?php echo esc_html($this->label($comment['comment_type'])); ?></span>
                </div>
            </header>

            <p class="proofment-website-client-feedback-comment-text"><?php echo esc_html($comment['comment_text']); ?></p>

            <dl class="proofment-website-client-feedback-comment-meta proofment-website-client-feedback-comment-meta-inline">
                <div><dt><?php esc_html_e('Page', 'proofment-website-client-feedback'); ?></dt><dd><a href="<?php echo esc_url($comment['page_url']); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html($comment['normalized_page_url']); ?></a></dd></div>
            </dl>

            <div class="proofment-website-client-feedback-comment-toolbar">
                <a class="button proofment-website-client-feedback-button-secondary" href="<?php echo esc_url($this->admin_comment_preview_url((int) $comment['comment_id'], (string) $comment['page_url'])); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('View comment', 'proofment-website-client-feedback'); ?></a>
                <button type="button" class="button proofment-website-client-feedback-button-secondary" data-copy-comment-url="<?php echo esc_url($comment['page_url']); ?>" data-copy-comment-id="<?php echo esc_attr((string) $comment['comment_id']); ?>"><?php esc_html_e('Copy comment link', 'proofment-website-client-feedback'); ?></button>
                <details class="proofment-website-client-feedback-inline-reply">
                    <summary class="button proofment-website-client-feedback-button-secondary"><?php echo esc_html($reply_label); ?></summary>
                    <div class="proofment-website-client-feedback-inline-reply-panel">
                        <?php if (!empty($comment_replies)) : ?>
                            <div class="proofment-website-client-feedback-comment-thread">
                                <?php foreach ($comment_replies as $reply) : ?>
                                    <div class="proofment-website-client-feedback-thread-reply">
                                        <strong><?php echo esc_html($reply['author_name']); ?></strong>
                                        <span><?php echo esc_html($this->label($reply['author_type'])); ?></span>
                                        <p><?php echo esc_html($reply['reply_text']); ?></p>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                        <form method="post" class="proofment-website-client-feedback-reply-form">
                            <?php wp_nonce_field('proofment_website_client_feedback_action', 'proofment_website_client_feedback_nonce'); ?>
                            <input type="hidden" name="proofment_website_client_feedback_action" value="admin_reply">
                            <input type="hidden" name="comment_id" value="<?php echo esc_attr((string) $comment['comment_id']); ?>">
                            <textarea name="reply_text" rows="3" placeholder="<?php esc_attr_e('Reply to this thread', 'proofment-website-client-feedback'); ?>"></textarea>
                            <div class="proofment-website-client-feedback-reply-actions">
                                <button class="button button-primary" type="submit"><?php esc_html_e('Reply', 'proofment-website-client-feedback'); ?></button>
                            </div>
                        </form>
                    </div>
                </details>
                <form method="post" class="proofment-website-client-feedback-inline-form">
                    <?php wp_nonce_field('proofment_website_client_feedback_action', 'proofment_website_client_feedback_nonce'); ?>
                    <input type="hidden" name="proofment_website_client_feedback_action" value="update_comment_status">
                    <input type="hidden" name="comment_id" value="<?php echo esc_attr((string) $comment['comment_id']); ?>">
                    <input type="hidden" name="status" value="<?php echo esc_attr('resolved' === $comment['status'] ? 'open' : 'resolved'); ?>">
                    <button class="button proofment-website-client-feedback-button-secondary" type="submit"><?php echo esc_html('resolved' === $comment['status'] ? __('Reopen', 'proofment-website-client-feedback') : __('Resolve', 'proofment-website-client-feedback')); ?></button>
                </form>
            </div>
        </article>
        <?php
    }

    public function approvals(): void
    {
        $this->header(__('Approvals', 'proofment-website-client-feedback'));
        $approvals = $this->repository->list_approvals();
        ?>
        <div class="proofment-website-client-feedback-panel">
            <?php if (!$approvals) : ?>
                <p class="proofment-website-client-feedback-empty"><?php esc_html_e('No page approvals yet.', 'proofment-website-client-feedback'); ?></p>
            <?php else : ?>
                <table class="widefat striped proofment-website-client-feedback-table">
                    <thead><tr><th><?php esc_html_e('Page', 'proofment-website-client-feedback'); ?></th><th><?php esc_html_e('Selected option', 'proofment-website-client-feedback'); ?></th><th><?php esc_html_e('Resolved comments', 'proofment-website-client-feedback'); ?></th><th><?php esc_html_e('Total comments', 'proofment-website-client-feedback'); ?></th><th><?php esc_html_e('Reviewer', 'proofment-website-client-feedback'); ?></th><th><?php esc_html_e('Updated', 'proofment-website-client-feedback'); ?></th></tr></thead>
                    <tbody>
                    <?php foreach ($approvals as $approval) : ?>
                        <tr>
                            <td><a href="<?php echo esc_url($approval['page_url']); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html($approval['normalized_page_url']); ?></a></td>
                            <td><span class="proofment-website-client-feedback-badge"><?php echo esc_html($this->label($approval['status'])); ?></span></td>
                            <td><?php echo esc_html((string) ($approval['resolved_comments'] ?? 0)); ?></td>
                            <td><?php echo esc_html((string) ($approval['total_comments'] ?? 0)); ?></td>
                            <td><?php echo esc_html($approval['reviewer_name']); ?></td>
                            <td><?php echo esc_html($approval['updated_at']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <?php
        $this->footer();
    }

    public function settings(): void
    {
        $this->header(__('Settings', 'proofment-website-client-feedback'));
        $settings = wp_parse_args(get_option('proofment_website_client_feedback_settings', []), Activator::default_settings());
        ?>
        <div class="proofment-website-client-feedback-settings-shell">
            <form method="post" action="options.php" class="proofment-website-client-feedback-panel proofment-website-client-feedback-settings-form">
                <?php settings_fields('proofment_website_client_feedback_settings_group'); ?>

                <section class="proofment-website-client-feedback-settings-section">
                    <div class="proofment-website-client-feedback-settings-section-head">
                        <h2><?php esc_html_e('Notifications', 'proofment-website-client-feedback'); ?></h2>
                        <p><?php esc_html_e('Choose who gets notified and which review events should trigger an email. Sender identity is handled by your WordPress mail plugin, such as FluentSMTP.', 'proofment-website-client-feedback'); ?></p>
                    </div>
                    <div class="proofment-website-client-feedback-settings-grid proofment-website-client-feedback-settings-grid-fields">
                        <div class="proofment-website-client-feedback-settings-field">
                            <label for="proofment-website-client-feedback-notification-recipients"><?php esc_html_e('Admin notification recipients', 'proofment-website-client-feedback'); ?></label>
                            <input id="proofment-website-client-feedback-notification-recipients" type="text" name="proofment_website_client_feedback_settings[notification_recipients]" value="<?php echo esc_attr((string) $settings['notification_recipients']); ?>">
                            <p><?php esc_html_e('Use one or more email addresses separated by commas. These recipients get internal Proofment alerts.', 'proofment-website-client-feedback'); ?></p>
                        </div>
                    </div>
                    <div class="proofment-website-client-feedback-settings-grid">
                        <?php $this->setting_toggle('email_notifications', __('Turn on email notifications', 'proofment-website-client-feedback'), __('Master switch for all Proofment emails. Turn this off if you want the review workflow to stay entirely inside WordPress.', 'proofment-website-client-feedback'), $settings); ?>
                        <?php $this->setting_toggle('notify_admin_new_comments', __('Notify admins on new comments', 'proofment-website-client-feedback'), __('Send an email whenever a reviewer creates a brand-new comment pin.', 'proofment-website-client-feedback'), $settings); ?>
                        <?php $this->setting_toggle('notify_admin_client_replies', __('Notify admins on client replies', 'proofment-website-client-feedback'), __('Send an email when a reviewer replies inside an existing thread.', 'proofment-website-client-feedback'), $settings); ?>
                        <?php $this->setting_toggle('notify_admin_page_approvals', __('Notify admins on page approvals', 'proofment-website-client-feedback'), __('Send an email when a reviewer approves a page, approves it with changes, or marks it as needing more work.', 'proofment-website-client-feedback'), $settings); ?>
                        <?php $this->setting_toggle('notify_reviewer_admin_replies', __('Notify commenters when others reply', 'proofment-website-client-feedback'), __('Send an email when someone else replies to a reviewer comment thread.', 'proofment-website-client-feedback'), $settings); ?>
                        <?php $this->setting_toggle('notify_reviewer_status_changes', __('Notify reviewers when comments are resolved or reopened', 'proofment-website-client-feedback'), __('Send an email when a comment moves between open and resolved so the reviewer knows what changed.', 'proofment-website-client-feedback'), $settings); ?>
                    </div>
                </section>

                <section class="proofment-website-client-feedback-settings-section">
                    <div class="proofment-website-client-feedback-settings-section-head">
                        <h2><?php esc_html_e('Reviewer identity', 'proofment-website-client-feedback'); ?></h2>
                        <p><?php esc_html_e('Control how much reviewer information you collect and whether email-based follow-ups are reliable.', 'proofment-website-client-feedback'); ?></p>
                    </div>
                    <div class="proofment-website-client-feedback-settings-grid">
                        <?php $this->setting_toggle('require_reviewer_email', __('Require reviewer email', 'proofment-website-client-feedback'), __('Recommended if you want reply and resolve emails to work consistently. If email stays optional, some reviewer notifications will be skipped.', 'proofment-website-client-feedback'), $settings); ?>
                        <?php $this->setting_toggle('show_reviewer_emails_to_reviewers', __('Show reviewer emails to other reviewers', 'proofment-website-client-feedback'), __('Leave this off unless everyone in the review round is comfortable seeing each other’s email address.', 'proofment-website-client-feedback'), $settings); ?>
                    </div>
                </section>

                <section class="proofment-website-client-feedback-settings-section">
                    <div class="proofment-website-client-feedback-settings-section-head">
                        <h2><?php esc_html_e('Review behavior', 'proofment-website-client-feedback'); ?></h2>
                        <p><?php esc_html_e('Set the default review experience for new rounds and define what reviewers are allowed to do on the frontend.', 'proofment-website-client-feedback'); ?></p>
                    </div>
                    <div class="proofment-website-client-feedback-settings-grid proofment-website-client-feedback-settings-grid-fields">
                        <div class="proofment-website-client-feedback-settings-field">
                            <label for="proofment-website-client-feedback-default-expiration"><?php esc_html_e('Default link expiration (days)', 'proofment-website-client-feedback'); ?></label>
                            <input id="proofment-website-client-feedback-default-expiration" type="number" min="1" max="365" name="proofment_website_client_feedback_settings[default_expiration_days]" value="<?php echo esc_attr((string) $settings['default_expiration_days']); ?>">
                            <p><?php esc_html_e('New review rounds start with this expiration length. You can still override it when you create a review link.', 'proofment-website-client-feedback'); ?></p>
                        </div>
                        <div class="proofment-website-client-feedback-settings-field">
                            <label for="proofment-website-client-feedback-toolbar-position"><?php esc_html_e('Toolbar position', 'proofment-website-client-feedback'); ?></label>
                            <select id="proofment-website-client-feedback-toolbar-position" name="proofment_website_client_feedback_settings[toolbar_position]"><option value="bottom" <?php selected($settings['toolbar_position'], 'bottom'); ?>><?php esc_html_e('Bottom', 'proofment-website-client-feedback'); ?></option><option value="top" <?php selected($settings['toolbar_position'], 'top'); ?>><?php esc_html_e('Top', 'proofment-website-client-feedback'); ?></option></select>
                            <p><?php esc_html_e('Choose where the Proofment toolbar sits during review mode. Bottom usually feels calmer on content-heavy sites.', 'proofment-website-client-feedback'); ?></p>
                        </div>
                    </div>
                    <div class="proofment-website-client-feedback-settings-grid">
                        <?php $this->setting_toggle('allow_client_page_approval', __('Allow client page approval', 'proofment-website-client-feedback'), __('Show the page approval action in the review toolbar. Reviewers still cannot approve a page while open comments remain.', 'proofment-website-client-feedback'), $settings); ?>
                        <?php $this->setting_toggle('allow_client_resolve_own', __('Allow clients to resolve their own comments', 'proofment-website-client-feedback'), __('Turn this on if you want reviewers to close out their own notes. Leave it off if your team should control final resolution.', 'proofment-website-client-feedback'), $settings); ?>
                    </div>
                </section>

                <section class="proofment-website-client-feedback-settings-section proofment-website-client-feedback-settings-section-danger">
                    <div class="proofment-website-client-feedback-settings-section-head">
                        <h2><?php esc_html_e('Privacy and retention', 'proofment-website-client-feedback'); ?></h2>
                        <p><?php esc_html_e('Define how long Proofment keeps activity history and whether uninstall should permanently remove stored review data.', 'proofment-website-client-feedback'); ?></p>
                    </div>
                    <div class="proofment-website-client-feedback-settings-grid proofment-website-client-feedback-settings-grid-fields">
                        <div class="proofment-website-client-feedback-settings-field">
                            <label for="proofment-website-client-feedback-data-retention"><?php esc_html_e('Activity retention (days)', 'proofment-website-client-feedback'); ?></label>
                            <input id="proofment-website-client-feedback-data-retention" type="number" min="1" max="3650" name="proofment_website_client_feedback_settings[data_retention_days]" value="<?php echo esc_attr((string) $settings['data_retention_days']); ?>">
                            <p><?php esc_html_e('Activity logs older than this are purged automatically. Review comments and approvals remain until you delete the session or uninstall with deletion enabled.', 'proofment-website-client-feedback'); ?></p>
                        </div>
                    </div>
                    <div class="proofment-website-client-feedback-settings-grid">
                        <?php $this->setting_toggle('delete_data_on_uninstall', __('Delete all Proofment data on uninstall', 'proofment-website-client-feedback'), __('Use this only if you want uninstalling the plugin to remove review rounds, comments, replies, approvals, and settings permanently.', 'proofment-website-client-feedback'), $settings); ?>
                    </div>
                </section>

                <div class="proofment-website-client-feedback-settings-actions">
                    <?php submit_button(__('Save settings', 'proofment-website-client-feedback'), 'primary', 'submit', false); ?>
                </div>
            </form>

            <aside class="proofment-website-client-feedback-settings-sidebar">
                <form method="post" class="proofment-website-client-feedback-panel proofment-website-client-feedback-settings-secondary">
                    <?php wp_nonce_field('proofment_website_client_feedback_action', 'proofment_website_client_feedback_nonce'); ?>
                    <input type="hidden" name="proofment_website_client_feedback_action" value="send_test_email">
                    <h2><?php esc_html_e('Diagnostics', 'proofment-website-client-feedback'); ?></h2>
                    <p><?php esc_html_e('Proofment controls who gets notified and why. Your mail plugin handles sender identity and delivery.', 'proofment-website-client-feedback'); ?></p>
                    <?php submit_button(__('Send test email', 'proofment-website-client-feedback'), 'secondary', 'submit', false); ?>
                </form>
                <?php $this->email_diagnostics($settings); ?>
            </aside>
        </div>
        <?php
        $this->footer();
    }

    private function planned_pages(array $session): array
    {
        $pages = RoundSummary::checklist($session, preg_split('/\R+/', $this->request_post_raw('planned_pages')));
        if (is_wp_error($pages)) {
            wp_die(esc_html($pages->get_error_message()), '', ['back_link' => true]);
        }
        return $pages;
    }

    private function save_round(): void
    {
        $id = $this->request_post_int('session_id');
        $session = $this->repository->get_session($id);
        $entry = esc_url_raw($this->request_post_raw('entry_url'));
        $entry = $session ? (new PermissionService())->starting_page($session, $entry) : '';
        if ('' === $entry) {
            wp_die('Choose a starting page inside the round scope.', '', ['back_link' => true]);
        }
        if (!$this->repository->update_round_pages($session, $entry, $this->planned_pages($session))) {
            wp_die('Unable to save review round.', '', ['back_link' => true]);
        }
        $this->redirect('proofment-website-client-feedback-sessions', ['round' => $id]);
    }

    private function summary(int $id): void
    {
        $session = $this->repository->get_session($id);
        if (!$session) {
            wp_die('Round unavailable.');
        }
        $settings = json_decode((string) $session['settings_json'], true);
        $link = add_query_arg('proofment_summary', $id, $session['entry_url']);
        ?>
        <h2><?php echo esc_html($session['session_name']); ?></h2>
        <?php if ($this->repository->has_unknown_pages($id)) : ?>
            <p role="alert">Some older records have an unrecognized page URL. Check the original URLs in the round export before signing off.</p>
        <?php endif; ?>
        <div><input type="text" readonly aria-label="Private summary link" value="<?php echo esc_url($link); ?>">
        <button type="button" class="button proofment-website-client-feedback-copy">Copy summary link</button></div>
        <table class="widefat striped"><thead><tr><th>Page</th><th>Decision</th><th>Open</th><th>Resolved</th><th>Latest activity</th></tr></thead><tbody>
        <?php foreach ((new RoundSummary())->pages($session) as $page) : ?>
            <tr><td><a href="<?php echo esc_url($page['thread'] ? $this->admin_comment_preview_url($page['thread'], $page['url']) : $page['url']); ?>"><?php echo esc_html($page['page']); ?></a></td>
            <td><?php echo esc_html(ucfirst(str_replace('_', ' ', $page['status']))); ?></td><td><?php echo (int) $page['open']; ?></td><td><?php echo (int) $page['resolved']; ?></td><td><?php echo esc_html($page['updated_at'] ?: '—'); ?></td></tr>
        <?php endforeach; ?>
        </tbody></table>
        <form method="post">
            <?php wp_nonce_field('proofment_website_client_feedback_action', 'proofment_website_client_feedback_nonce'); ?>
            <input type="hidden" name="proofment_website_client_feedback_action" value="save_round">
            <input type="hidden" name="session_id" value="<?php echo (int) $id; ?>">
            <p><label>Starting page <input type="url" required name="entry_url" value="<?php echo esc_url($session['entry_url']); ?>"></label></p>
            <p><label>Pages to review (one URL per line)<br><textarea name="planned_pages" rows="5" class="large-text"><?php echo esc_textarea(implode("\n", $settings['planned_pages'] ?? [])); ?></textarea></label></p>
            <button class="button button-primary">Save round</button>
        </form>
        <?php
    }

    private function handle_create_session(): void
    {
        $tokens = new TokenService();
        $raw = $tokens->generate_token();
        $invite_code = $this->repository->generate_unique_invite_code($tokens);
        $post_ids = [];
        $patterns = array_filter(array_map('trim', preg_split('/\R+/', $this->request_post_raw('allowed_url_patterns'))));
        $scope_type = 'entire_site';
        if (!empty($patterns)) {
            $scope_type = 'url_patterns';
        }

        $entry = esc_url_raw($this->request_post_raw('entry_url') ?: home_url('/'));
        $entry = (new PermissionService())->starting_page(['scope_type' => $scope_type, 'allowed_url_patterns' => wp_json_encode($patterns)], $entry);
        if ('' === $entry) {
            wp_die(esc_html__('Choose a starting page inside the round scope.', 'proofment-website-client-feedback'), '', ['back_link' => true]);
        }

        $expires = null;
        $expiration_preset = $this->request_post_raw('expiration_preset');
        $today = current_datetime()->setTime(0, 0);
        if ('custom' === $expiration_preset) {
            $value = $this->request_post_raw('expires_at');
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, wp_timezone());
            if (!$date || $date->format('Y-m-d') !== $value || $date < $today) {
                wp_die(esc_html__('Choose today or a future date.', 'proofment-website-client-feedback'), '', ['back_link' => true]);
            }
        } elseif ('none' !== $expiration_preset) {
            $days = filter_var($expiration_preset, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 365]]);
            if (!$days) {
                wp_die(esc_html__('Invalid expiration.', 'proofment-website-client-feedback'));
            }
            $date = $today->modify('+' . $days . ' days');
        }
        if (isset($date)) {
            $expires = $date->setTime(23, 59, 59)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        }

        $pages = $this->planned_pages(['scope_type' => $scope_type, 'allowed_url_patterns' => wp_json_encode($patterns)]);
        $id = $this->repository->create_session([
            'session_name' => Sanitizer::text_field($this->request_post_raw('session_name')),
            'scope_type' => $scope_type,
            'allowed_post_ids' => $post_ids,
            'allowed_url_patterns' => array_map(static fn($v) => Sanitizer::text_field($v, 191), $patterns),
            'expires_at' => $expires ?: null,
            'entry_url' => $entry,
            'settings' => ['planned_pages' => $pages],
        ], $tokens->hash_secret($raw), $invite_code);

        if (!$id) {
            wp_die('Unable to create review round.', '', ['back_link' => true]);
        }
        set_transient('proofment_website_client_feedback_new_link_' . get_current_user_id(), [
            'session_id' => $id,
            'url' => $this->review_url_for($invite_code, [
                'scope_type' => $scope_type,
                'entry_url' => $entry,
                'allowed_post_ids' => wp_json_encode($post_ids),
                'allowed_url_patterns' => wp_json_encode(array_map(static fn($v) => Sanitizer::text_field($v, 191), $patterns)),
            ]),
        ], 10 * MINUTE_IN_SECONDS);

        $this->redirect('proofment-website-client-feedback-sessions', ['proofment_website_client_feedback_notice' => 'created']);
    }

    private function handle_regenerate_token(): void
    {
        $tokens = new TokenService();
        $raw = $tokens->generate_token();
        $invite_code = $this->repository->generate_unique_invite_code($tokens);
        $session_id = $this->request_post_int('session_id');

        if (!$this->repository->regenerate_session_token($session_id, $tokens->hash_secret($raw), $invite_code)) {
            wp_die('Check the starting page before regenerating the link.', '', ['back_link' => true]);
        }
        $session = $this->repository->get_session($session_id);
        set_transient('proofment_website_client_feedback_new_link_' . get_current_user_id(), [
            'session_id' => $session_id,
            'url' => $this->review_url_for($invite_code, $session ?: []),
        ], 10 * MINUTE_IN_SECONDS);

        $this->redirect('proofment-website-client-feedback-sessions', ['proofment_website_client_feedback_notice' => 'regenerated']);
    }

    private function handle_admin_reply(): void
    {
        $comment_id = $this->request_post_int('comment_id');
        $text = Sanitizer::plain_text($this->request_post_raw('reply_text'), 5000);
        $comment = $this->repository->get_comment($comment_id);

        if ($comment && '' !== $text) {
            $user = wp_get_current_user();
            $reply_id = $this->repository->create_reply([
                'comment_id' => $comment_id,
                'author_name' => $user->display_name ?: $user->user_login,
                'author_email' => $user->user_email,
                'author_type' => 'admin',
                'reply_text' => $text,
                'actor_id' => get_current_user_id(),
            ]);
        }

        if (empty($reply_id)) {
            wp_die('Unable to save reply.', '', ['back_link' => true]);
        }
        $this->redirect('proofment-website-client-feedback-comments', ['proofment_website_client_feedback_notice' => 'reply']);
    }

    private function one_time_link_notice(): void
    {
        $link = get_transient('proofment_website_client_feedback_new_link_' . get_current_user_id());
        if (!$link || empty($link['url'])) {
            return;
        }
        delete_transient('proofment_website_client_feedback_new_link_' . get_current_user_id());
        ?>
        <div class="proofment-website-client-feedback-link-notice">
            <strong><?php esc_html_e('Private review link generated', 'proofment-website-client-feedback'); ?></strong>
            <p><?php esc_html_e('Copy this invite link now. For security, Proofment will not show this exact code again.', 'proofment-website-client-feedback'); ?></p>
            <input type="text" readonly value="<?php echo esc_url($link['url']); ?>">
            <button type="button" class="button proofment-website-client-feedback-copy"><?php esc_html_e('Copy link', 'proofment-website-client-feedback'); ?></button>
            <span class="screen-reader-text" role="status" aria-live="polite" data-proofment-website-client-feedback-copy-status></span>
        </div>
        <?php
    }

    private function action_button(string $action, int $session_id, string $label, string $class = ''): void
    {
        ?>
        <form method="post" class="proofment-website-client-feedback-action-form">
            <?php wp_nonce_field('proofment_website_client_feedback_action', 'proofment_website_client_feedback_nonce'); ?>
            <input type="hidden" name="proofment_website_client_feedback_action" value="<?php echo esc_attr($action); ?>">
            <input type="hidden" name="session_id" value="<?php echo esc_attr((string) $session_id); ?>">
            <button class="button <?php echo esc_attr($class); ?>" type="submit"><?php echo esc_html($label); ?></button>
        </form>
        <?php
    }

    private function export_url(int $session_id): string
    {
        return add_query_arg(
            [
                'session_id' => $session_id,
                '_wpnonce' => wp_create_nonce('wp_rest'),
            ],
            rest_url('proofment-website-client-feedback/v1/admin/export/comments')
        );
    }

    private function admin_comment_preview_url(int $comment_id, string $page_url): string
    {
        return add_query_arg('proofment_website_client_feedback_admin_comment', $comment_id, $page_url);
    }

    private function review_url_for(string $invite_code, array $session): string
    {
        $base = !empty($session['entry_url']) ? esc_url_raw((string) $session['entry_url']) : home_url('/');

        return add_query_arg('proofment', rawurlencode($invite_code), $base);
    }

    private function checkbox(string $key, string $label, array $settings): void
    {
        ?>
        <label class="proofment-website-client-feedback-check"><input type="checkbox" name="proofment_website_client_feedback_settings[<?php echo esc_attr($key); ?>]" value="1" <?php checked(!empty($settings[$key])); ?>> <?php echo esc_html($label); ?></label>
        <?php
    }

    private function setting_toggle(string $key, string $label, string $description, array $settings): void
    {
        ?>
        <label class="proofment-website-client-feedback-setting-card">
            <span class="proofment-website-client-feedback-setting-card-top">
                <span class="proofment-website-client-feedback-setting-card-copy">
                    <strong><?php echo esc_html($label); ?></strong>
                    <span><?php echo esc_html($description); ?></span>
                </span>
                <span class="proofment-website-client-feedback-setting-card-control">
                    <input type="checkbox" name="proofment_website_client_feedback_settings[<?php echo esc_attr($key); ?>]" value="1" <?php checked(!empty($settings[$key])); ?>>
                </span>
            </span>
        </label>
        <?php
    }

    private function header(string $title): void
    {
        $page = sanitize_key($this->request_get_raw('page'));
        $is_dashboard = 'proofment-website-client-feedback' === $page;
        ?>
        <div class="wrap proofment-website-client-feedback-admin">
            <div class="proofment-website-client-feedback-header">
                <div class="proofment-website-client-feedback-header-brand">
                    <div class="proofment-website-client-feedback-header-logo-wrap" aria-hidden="true">
                        <?php if ($is_dashboard) : ?>
                            <img class="proofment-website-client-feedback-header-logo proofment-website-client-feedback-header-logo-dashboard" src="<?php echo esc_url(PROOFMENT_WEBSITE_CLIENT_FEEDBACK_URL . 'assets/shared/proofment-website-client-feedback_logo.png'); ?>" alt="<?php esc_attr_e('Proofment', 'proofment-website-client-feedback'); ?>">
                        <?php else : ?>
                            <img class="proofment-website-client-feedback-header-icon" src="<?php echo esc_url(PROOFMENT_WEBSITE_CLIENT_FEEDBACK_URL . 'assets/shared/proofment-website-client-feedback_icon.png'); ?>" alt="<?php esc_attr_e('Proofment', 'proofment-website-client-feedback'); ?>">
                        <?php endif; ?>
                    </div>
                    <div>
                        <h1><?php echo esc_html($title); ?></h1>
                    <p><?php esc_html_e('Collect client feedback directly on your website and manage approvals without messy email threads.', 'proofment-website-client-feedback'); ?></p>
                    </div>
                </div>
                <a class="button button-primary" href="<?php echo esc_url(admin_url('admin.php?page=proofment-website-client-feedback-sessions')); ?>"><?php esc_html_e('New review round', 'proofment-website-client-feedback'); ?></a>
            </div>
            <?php $this->render_notice(); ?>
        <?php
    }

    private function footer(): void
    {
        echo '</div>';
    }

    private function redirect(string $page, array $args = []): void
    {
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php?page=' . $page)));
        exit;
    }

    private function label(string $key): string
    {
        $labels = [
            'active_sessions' => __('Active review rounds', 'proofment-website-client-feedback'),
            'open_comments' => __('Open comments', 'proofment-website-client-feedback'),
            'resolved_comments' => __('Resolved comments', 'proofment-website-client-feedback'),
            'approved_pages' => __('Approved pages', 'proofment-website-client-feedback'),
            'needs_work' => __('Pages needing work', 'proofment-website-client-feedback'),
            'active' => __('Active', 'proofment-website-client-feedback'),
            'disabled' => __('Disabled', 'proofment-website-client-feedback'),
            'expired' => __('Expired', 'proofment-website-client-feedback'),
            'entire_site' => __('Entire website', 'proofment-website-client-feedback'),
            'url_patterns' => __('URL patterns', 'proofment-website-client-feedback'),
            'resolved' => __('Resolved', 'proofment-website-client-feedback'),
            'in_review' => __('In review', 'proofment-website-client-feedback'),
            'approved_with_changes' => __('Approved with changes', 'proofment-website-client-feedback'),
            'notification_sent' => __('Notification sent', 'proofment-website-client-feedback'),
            'notification_failed' => __('Notification failed', 'proofment-website-client-feedback'),
            'notification_skipped' => __('Notification skipped', 'proofment-website-client-feedback'),
        ];

        return $labels[$key] ?? ucwords(str_replace('_', ' ', $key));
    }

    private function render_notice(): void
    {
        $notice = sanitize_key($this->request_get_raw('proofment_website_client_feedback_notice'));
        if ('' === $notice) {
            return;
        }

        $messages = [
            'created' => __('Review link created.', 'proofment-website-client-feedback'),
            'regenerated' => __('Private review link regenerated.', 'proofment-website-client-feedback'),
            'disabled' => __('Review round disabled.', 'proofment-website-client-feedback'),
            'deleted' => __('Review round deleted.', 'proofment-website-client-feedback'),
            'status' => __('Comment updated.', 'proofment-website-client-feedback'),
            'reply' => __('Reply posted.', 'proofment-website-client-feedback'),
            'test_email_sent' => __('Test email sent to the configured notification recipients.', 'proofment-website-client-feedback'),
            'test_email_disabled' => __('Email notifications are disabled. Enable them before sending a test email.', 'proofment-website-client-feedback'),
            'test_email_no_recipients' => __('Proofment could not find any valid notification recipient email addresses.', 'proofment-website-client-feedback'),
            'test_email_failed' => __('Proofment could not send the test email. Check your recipients and WordPress mail transport.', 'proofment-website-client-feedback'),
        ];

        if (!isset($messages[$notice])) {
            return;
        }

        $class = in_array($notice, ['test_email_failed', 'test_email_disabled', 'test_email_no_recipients'], true) ? 'notice notice-error' : 'notice notice-success';
        printf('<div class="%1$s"><p>%2$s</p></div>', esc_attr($class), esc_html($messages[$notice]));
    }

    private function email_diagnostics(array $settings): void
    {
        $raw = (string) ($settings['notification_recipients'] ?? '');
        $recipients = array_values(array_filter(array_map('sanitize_email', preg_split('/[\s,]+/', $raw)), 'is_email'));
        $test = get_transient('proofment_website_client_feedback_test_email_result_' . get_current_user_id());
        /* translators: %d: number of configured email recipients. */
        $recipient_summary = $recipients ? sprintf(_n('%d recipient configured.', '%d recipients configured.', count($recipients), 'proofment-website-client-feedback'), count($recipients)) : __('No valid recipients configured.', 'proofment-website-client-feedback');
        /* translators: %s: mail transport result reason. */
        $test_reason = is_array($test) ? sprintf(__('Reason: %s', 'proofment-website-client-feedback'), (string) ($test['reason'] ?? 'unknown')) : '';
        /* translators: %s: mailer error message. */
        $test_error = !empty($test['error']) ? sprintf(__('Mail error: %s', 'proofment-website-client-feedback'), (string) $test['error']) : '';
        ?>
        <div class="proofment-website-client-feedback-panel proofment-website-client-feedback-settings proofment-website-client-feedback-settings-secondary">
            <h2><?php esc_html_e('Email diagnostics', 'proofment-website-client-feedback'); ?></h2>
            <p><?php echo !empty($settings['email_notifications']) ? esc_html__('Email notifications are enabled.', 'proofment-website-client-feedback') : esc_html__('Email notifications are disabled.', 'proofment-website-client-feedback'); ?></p>
            <p><?php echo esc_html($recipient_summary); ?></p>
            <?php if ($recipients) : ?>
                <ul class="proofment-website-client-feedback-diagnostics-list">
                    <?php foreach ($recipients as $recipient) : ?>
                        <li><?php echo esc_html($recipient); ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?php if (is_array($test)) : ?>
                <div class="proofment-website-client-feedback-diagnostics-result">
                    <strong><?php esc_html_e('Last test result', 'proofment-website-client-feedback'); ?></strong>
                    <p><?php echo !empty($test['sent']) ? esc_html__('Sent successfully.', 'proofment-website-client-feedback') : esc_html__('Send failed.', 'proofment-website-client-feedback'); ?></p>
                    <p><?php echo esc_html($test_reason); ?></p>
                    <?php if ('' !== $test_error) : ?>
                        <p><?php echo esc_html($test_error); ?></p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
            <div class="proofment-website-client-feedback-diagnostics-note">
                <strong><?php esc_html_e('Not receiving emails?', 'proofment-website-client-feedback'); ?></strong>
                <p><?php esc_html_e('Proofment sends through WordPress. If your test email shows as sent but nothing arrives, configure an SMTP plugin such as FluentSMTP or WP Mail SMTP. The free versions are enough for most sites.', 'proofment-website-client-feedback'); ?></p>
            </div>
        </div>
        <?php
    }
}
