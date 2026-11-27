<?php
/**
 * Email notifications.
 *
 * @package ProofmentWebsiteClientFeedback
 */

namespace Herospace\ProofmentWebsiteClientFeedback\Email;

use Herospace\ProofmentWebsiteClientFeedback\Activator;
use Herospace\ProofmentWebsiteClientFeedback\Database\Repository;

if (!defined('ABSPATH')) {
    exit;
}

class Notifications
{
    private Repository $repository;
    private Mailer $mailer;

    public function __construct()
    {
        $this->repository = new Repository();
        $this->mailer = new Mailer();
    }

    public function register_hooks(): void
    {
        add_action('proofment_website_client_feedback_after_comment_created', [$this, 'handle_comment_created'], 10, 2);
        add_action('proofment_website_client_feedback_after_reply_created', [$this, 'handle_reply_created'], 10, 2);
        add_action('proofment_website_client_feedback_after_status_changed', [$this, 'handle_status_changed'], 10, 4);
        add_action('proofment_website_client_feedback_after_page_approved', [$this, 'handle_page_approved'], 10, 2);
    }

    private function settings(): array
    {
        $settings = get_option('proofment_website_client_feedback_settings', []);

        return wp_parse_args(is_array($settings) ? $settings : [], Activator::default_settings());
    }

    private function enabled(): bool
    {
        $settings = $this->settings();
        return !empty($settings['email_notifications']);
    }

    private function event_enabled(string $setting_key): bool
    {
        $settings = $this->settings();

        return !empty($settings[$setting_key]);
    }

    private function recipients(): array
    {
        $settings = $this->settings();
        $raw = (string) ($settings['notification_recipients'] ?? get_option('admin_email'));
        $emails = array_filter(array_map('sanitize_email', preg_split('/[\s,]+/', $raw)));
        $emails = array_filter($emails, 'is_email');

        return apply_filters('proofment_website_client_feedback_comment_notification_recipients', $emails);
    }

    public function handle_comment_created(int $comment_id, array $data): void
    {
        if (!$this->enabled() || !$this->event_enabled('notify_admin_new_comments')) {
            return;
        }

        $this->mailer->send([
            'to' => $this->recipients(),
            'subject' => sprintf(
                /* translators: 1: reviewer display name, 2: comment ID. */
                __('New comment from %1$s on comment #%2$d', 'proofment-website-client-feedback'),
                $this->display_name((string) ($data['author_name'] ?? 'Someone')),
                $comment_id
            ),
            'message' => $this->adminCommentMessage($comment_id, $data),
            'headers' => ['Content-Type: text/html; charset=UTF-8'],
            'event' => 'admin_new_comment',
            'session_id' => (int) ($data['session_id'] ?? 0),
            'object_type' => 'comment',
            'object_id' => $comment_id,
            'context' => [
                'recipient_type' => 'admin',
            ],
        ]);
    }

    public function handle_reply_created(int $reply_id, array $data): void
    {
        $comment = $this->repository->get_comment((int) ($data['comment_id'] ?? 0));
        if (!$comment) {
            return;
        }

        if ('client' === ($data['author_type'] ?? '')) {
            $this->notify_admin_reply($reply_id, $comment, $data);
        }

        $this->notify_comment_author_reply($reply_id, $comment, $data);
    }

    public function handle_page_approved(int $approval_id, array $data): void
    {
        if (!$this->enabled() || !$this->event_enabled('notify_admin_page_approvals')) {
            return;
        }

        $this->mailer->send([
            'to' => $this->recipients(),
            'subject' => sprintf(
                /* translators: 1: reviewer display name, 2: approval ID. */
                __('Page approval update from %1$s for #%2$d', 'proofment-website-client-feedback'),
                $this->display_name((string) ($data['reviewer_name'] ?? 'Someone')),
                $approval_id
            ),
            'message' => $this->adminApprovalMessage($approval_id, $data),
            'headers' => ['Content-Type: text/html; charset=UTF-8'],
            'event' => 'admin_page_approval',
            'session_id' => (int) ($data['session_id'] ?? 0),
            'object_type' => 'approval',
            'object_id' => $approval_id,
            'context' => [
                'recipient_type' => 'admin',
            ],
        ]);
    }

    public function handle_status_changed(int $comment_id, string $status, string $actor_type = 'admin', int $actor_id = 0): void
    {
        if (!$this->enabled() || !$this->event_enabled('notify_reviewer_status_changes')) {
            return;
        }

        $comment = $this->repository->get_comment($comment_id);
        if (!$comment) {
            return;
        }

        $email = sanitize_email((string) ($comment['author_email'] ?? ''));
        if (!is_email($email)) {
            $this->mailer->send([
                'to' => [],
                'subject' => '',
                'message' => '',
                'event' => 'reviewer_status_change',
                'session_id' => (int) ($comment['session_id'] ?? 0),
                'object_type' => 'comment',
                'object_id' => $comment_id,
                'context' => [
                    'recipient_type' => 'reviewer',
                    'reason' => 'missing_reviewer_email',
                    'status' => $status,
                ],
            ]);
            return;
        }

        if ('client' === $actor_type && (int) ($comment['reviewer_session_id'] ?? 0) === $actor_id) {
            return;
        }

        $this->mailer->send([
            'to' => [$email],
            'subject' => sprintf(
                /* translators: %d: comment ID. */
                'resolved' === $status ? __('Your comment #%d was resolved', 'proofment-website-client-feedback') : __('Your comment #%d was reopened', 'proofment-website-client-feedback'),
                $comment_id
            ),
            'message' => $this->reviewerStatusMessage($comment, $status),
            'headers' => ['Content-Type: text/html; charset=UTF-8'],
            'event' => 'reviewer_status_change',
            'session_id' => (int) ($comment['session_id'] ?? 0),
            'object_type' => 'comment',
            'object_id' => $comment_id,
            'context' => [
                'recipient_type' => 'reviewer',
                'status' => $status,
                'actor_type' => $actor_type,
            ],
        ]);
    }

    public function send_test_admin_email(): array
    {
        if (!$this->enabled()) {
            return [
                'sent' => false,
                'reason' => 'notifications_disabled',
                'recipient_count' => 0,
                'recipients' => [],
                'error' => '',
            ];
        }

        $recipients = $this->recipients();
        $sent = $this->mailer->send([
            'to' => $this->recipients(),
            'subject' => __('Proofment test email', 'proofment-website-client-feedback'),
            'message' => $this->wrap_email(
                __('This is a test email from Proofment.', 'proofment-website-client-feedback'),
                [
                    __('Recipients', 'proofment-website-client-feedback') => implode(', ', $recipients),
                ],
                esc_html__('If you received this message, the current Proofment notification transport is working.', 'proofment-website-client-feedback')
            ),
            'headers' => ['Content-Type: text/html; charset=UTF-8'],
            'event' => 'admin_test_email',
            'object_type' => 'notification',
            'context' => [
                'recipient_type' => 'admin',
            ],
        ]);

        $result = $this->mailer->last_result();

        return [
            'sent' => $sent,
            'reason' => (string) ($result['reason'] ?? ($sent ? 'wp_mail' : 'unknown')),
            'recipient_count' => (int) ($result['recipient_count'] ?? count($recipients)),
            'recipients' => $recipients,
            'error' => (string) ($result['error'] ?? ''),
        ];
    }

    private function notify_admin_reply(int $reply_id, array $comment, array $reply): void
    {
        if (!$this->enabled() || !$this->event_enabled('notify_admin_client_replies')) {
            return;
        }

        $this->mailer->send([
            'to' => $this->recipients(),
            'subject' => sprintf(
                /* translators: 1: reviewer display name, 2: comment ID. */
                __('New reply from %1$s on comment #%2$d', 'proofment-website-client-feedback'),
                $this->display_name((string) ($reply['author_name'] ?? 'Someone')),
                (int) ($comment['comment_id'] ?? 0)
            ),
            'message' => $this->adminReplyMessage($reply_id, $comment, $reply),
            'headers' => ['Content-Type: text/html; charset=UTF-8'],
            'event' => 'admin_client_reply',
            'session_id' => (int) ($comment['session_id'] ?? 0),
            'object_type' => 'reply',
            'object_id' => $reply_id,
            'context' => [
                'recipient_type' => 'admin',
            ],
        ]);
    }

    private function notify_comment_author_reply(int $reply_id, array $comment, array $reply): void
    {
        if (!$this->enabled() || !$this->event_enabled('notify_reviewer_admin_replies')) {
            return;
        }

        if (!$this->should_notify_comment_author_for_reply($comment, $reply)) {
            return;
        }

        $email = $this->normalized_email((string) ($comment['author_email'] ?? ''));
        if ('' === $email) {
            $this->mailer->send([
                'to' => [],
                'subject' => '',
                'message' => '',
                'event' => 'comment_author_reply',
                'session_id' => (int) ($comment['session_id'] ?? 0),
                'object_type' => 'reply',
                'object_id' => $reply_id,
                'context' => [
                    'recipient_type' => 'reviewer',
                    'reason' => 'missing_reviewer_email',
                    'reply_author_type' => sanitize_key((string) ($reply['author_type'] ?? '')),
                ],
            ]);
            return;
        }

        $this->mailer->send([
            'to' => [$email],
            'subject' => sprintf(
                /* translators: 1: replier display name, 2: comment ID. */
                __('New reply from %1$s on your comment #%2$d', 'proofment-website-client-feedback'),
                $this->display_name((string) ($reply['author_name'] ?? 'Someone')),
                (int) ($comment['comment_id'] ?? 0)
            ),
            'message' => $this->commentAuthorReplyMessage($comment, $reply),
            'headers' => ['Content-Type: text/html; charset=UTF-8'],
            'event' => 'comment_author_reply',
            'session_id' => (int) ($comment['session_id'] ?? 0),
            'object_type' => 'reply',
            'object_id' => $reply_id,
            'context' => [
                'recipient_type' => 'reviewer',
                'reply_author_type' => sanitize_key((string) ($reply['author_type'] ?? '')),
            ],
        ]);
    }

    private function should_notify_comment_author_for_reply(array $comment, array $reply): bool
    {
        if (
            'client' === ($reply['author_type'] ?? '')
            && (int) ($reply['actor_id'] ?? 0) > 0
            && (int) ($comment['reviewer_session_id'] ?? 0) > 0
            && (int) ($reply['actor_id'] ?? 0) === (int) ($comment['reviewer_session_id'] ?? 0)
        ) {
            return false;
        }

        $comment_email = $this->normalized_email((string) ($comment['author_email'] ?? ''));
        $reply_email = $this->normalized_email((string) ($reply['author_email'] ?? ''));

        if ('' !== $comment_email && '' !== $reply_email && $comment_email === $reply_email) {
            return false;
        }

        return true;
    }

    private function normalized_email(string $email): string
    {
        $normalized = strtolower(sanitize_email($email));

        return is_email($normalized) ? $normalized : '';
    }

    private function adminCommentMessage(int $comment_id, array $data): string
    {
        return $this->wrap_email(
            sprintf(
                /* translators: %s: reviewer display name. */
                __('%s added a new comment.', 'proofment-website-client-feedback'),
                $this->display_name((string) ($data['author_name'] ?? 'Someone'))
            ),
            [
                __('Comment', 'proofment-website-client-feedback') => '#' . $comment_id,
                __('Author', 'proofment-website-client-feedback') => (string) ($data['author_name'] ?? ''),
                __('Page', 'proofment-website-client-feedback') => esc_url_raw((string) ($data['page_url'] ?? '')),
                __('Type', 'proofment-website-client-feedback') => ucfirst((string) ($data['comment_type'] ?? 'general')),
                __('Priority', 'proofment-website-client-feedback') => ucfirst((string) ($data['priority'] ?? 'normal')),
            ],
            (string) ($data['comment_text'] ?? ''),
            add_query_arg('proofment_website_client_feedback_admin_comment', $comment_id, $data['page_url']),
            __('Review in admin', 'proofment-website-client-feedback')
        );
    }

    private function adminReplyMessage(int $reply_id, array $comment, array $reply): string
    {
        return $this->wrap_email(
            sprintf(
                /* translators: %s: reviewer display name. */
                __('%s replied to a comment thread.', 'proofment-website-client-feedback'),
                $this->display_name((string) ($reply['author_name'] ?? 'Someone'))
            ),
            [
                __('Reply', 'proofment-website-client-feedback') => '#' . $reply_id,
                __('Comment', 'proofment-website-client-feedback') => '#' . (int) ($comment['comment_id'] ?? 0),
                __('Author', 'proofment-website-client-feedback') => (string) ($reply['author_name'] ?? ''),
                __('Page', 'proofment-website-client-feedback') => esc_url_raw((string) ($comment['page_url'] ?? '')),
            ],
            sprintf(
                '<strong>%s</strong><br>%s<br><br><strong>%s</strong><br>%s',
                esc_html__('Original comment', 'proofment-website-client-feedback'),
                nl2br(esc_html((string) ($comment['comment_text'] ?? ''))),
                esc_html__('Reply', 'proofment-website-client-feedback'),
                nl2br(esc_html((string) ($reply['reply_text'] ?? '')))
            ),
            add_query_arg('proofment_website_client_feedback_admin_comment', (int) $comment['comment_id'], $comment['page_url']),
            __('Review in admin', 'proofment-website-client-feedback')
        );
    }

    private function adminApprovalMessage(int $approval_id, array $data): string
    {
        return $this->wrap_email(
            sprintf(
                /* translators: %s: reviewer display name. */
                __('%s updated a page approval.', 'proofment-website-client-feedback'),
                $this->display_name((string) ($data['reviewer_name'] ?? 'Someone'))
            ),
            [
                __('Approval', 'proofment-website-client-feedback') => '#' . $approval_id,
                __('Reviewer', 'proofment-website-client-feedback') => (string) ($data['reviewer_name'] ?? ''),
                __('Page', 'proofment-website-client-feedback') => esc_url_raw((string) ($data['page_url'] ?? '')),
                __('Status', 'proofment-website-client-feedback') => $this->approvalLabel((string) ($data['status'] ?? '')),
            ],
            '',
            add_query_arg('round', (int) $data['session_id'], admin_url('admin.php?page=proofment-website-client-feedback-sessions')),
            __('Review in admin', 'proofment-website-client-feedback')
        );
    }

    private function commentAuthorReplyMessage(array $comment, array $reply): string
    {
        return $this->wrap_email(
            sprintf(
                /* translators: %s: reply author display name. */
                __('%s replied to your comment.', 'proofment-website-client-feedback'),
                $this->display_name((string) ($reply['author_name'] ?? 'Someone'))
            ),
            [
                __('Comment', 'proofment-website-client-feedback') => '#' . (int) ($comment['comment_id'] ?? 0),
                __('Page', 'proofment-website-client-feedback') => esc_url_raw((string) ($comment['page_url'] ?? '')),
                __('Replied by', 'proofment-website-client-feedback') => (string) ($reply['author_name'] ?? ''),
            ],
            sprintf(
                '<strong>%s</strong><br>%s<br><br><strong>%s</strong><br>%s',
                esc_html__('Your comment', 'proofment-website-client-feedback'),
                nl2br(esc_html((string) ($comment['comment_text'] ?? ''))),
                esc_html__('Reply', 'proofment-website-client-feedback'),
                nl2br(esc_html((string) ($reply['reply_text'] ?? '')))
            ),
            $this->thread_url($comment), __('Open thread', 'proofment-website-client-feedback')
        );
    }

    private function reviewerStatusMessage(array $comment, string $status): string
    {
        return $this->wrap_email(
            'resolved' === $status
                ? __('Your Proofment comment was marked resolved.', 'proofment-website-client-feedback')
                : __('Your Proofment comment was reopened.', 'proofment-website-client-feedback'),
            [
                __('Comment', 'proofment-website-client-feedback') => '#' . (int) ($comment['comment_id'] ?? 0),
                __('Page', 'proofment-website-client-feedback') => esc_url_raw((string) ($comment['page_url'] ?? '')),
            ],
            nl2br(esc_html((string) ($comment['comment_text'] ?? ''))),
            $this->thread_url($comment), __('Open thread', 'proofment-website-client-feedback')
        );
    }

    private function thread_url(array $comment): string
    {
        $url = remove_query_arg(['proofment', 'proofment_website_client_feedback_review', 'proofment_website_client_feedback_admin_comment'], $comment['page_url']);
        return add_query_arg('proofment_comment', (int) $comment['comment_id'], $url);
    }

    private function wrap_email(string $headline, array $meta = [], string $body = '', string $button_url = '', string $button_label = ''): string
    {
        $logo = esc_url(PROOFMENT_WEBSITE_CLIENT_FEEDBACK_URL . 'assets/shared/proofment-website-client-feedback_logo.png');
        $meta_html = '';

        foreach ($meta as $label => $value) {
            if ('' === trim((string) $value)) {
                continue;
            }

            $display = filter_var($value, FILTER_VALIDATE_URL)
                ? '<a href="' . esc_url((string) $value) . '" style="color:#2563eb;text-decoration:none;">' . esc_html((string) $value) . '</a>'
                : esc_html((string) $value);

            $meta_html .= '<tr>'
                . '<td style="padding:8px 0;color:#667085;font-size:13px;font-weight:600;vertical-align:top;width:110px;">' . esc_html($label) . '</td>'
                . '<td style="padding:8px 0;color:#172033;font-size:14px;vertical-align:top;">' . $display . '</td>'
                . '</tr>';
        }

        $button_html = '';
        if ('' !== $button_url && '' !== $button_label) {
            $button_html = '<p style="margin:24px 0 0;">'
                . '<a href="' . esc_url($button_url) . '" style="display:inline-block;padding:12px 18px;border-radius:10px;background:#2563eb;color:#ffffff;text-decoration:none;font-weight:700;">'
                . esc_html($button_label)
                . '</a></p>';
        }

        return '<!doctype html><html><body style="margin:0;padding:24px;background:#f4f7fb;font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Arial,sans-serif;color:#172033;">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:640px;margin:0 auto;background:#ffffff;border:1px solid #d8e0ea;border-radius:18px;overflow:hidden;">'
            . '<tr><td style="padding:24px 28px 18px;border-bottom:1px solid #edf1f6;background:#ffffff;">'
            . '<img src="' . $logo . '" alt="' . esc_attr__('Proofment', 'proofment-website-client-feedback') . '" style="display:block;height:28px;width:auto;max-width:220px;">'
            . '</td></tr>'
            . '<tr><td style="padding:28px;">'
            . '<h1 style="margin:0 0 18px;font-size:24px;line-height:1.2;color:#172033;">' . esc_html($headline) . '</h1>'
            . ($meta_html ? '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="border-collapse:collapse;margin:0 0 20px;">' . $meta_html . '</table>' : '')
            . ($body !== '' ? '<div style="padding:18px 20px;border-radius:14px;background:#f8fafc;border:1px solid #edf1f6;color:#243244;font-size:15px;line-height:1.6;">' . $body . '</div>' : '')
            . $button_html
            . '</td></tr></table></body></html>';
    }

    private function display_name(string $name): string
    {
        $name = trim($name);

        return '' !== $name ? $name : __('Someone', 'proofment-website-client-feedback');
    }

    private function approvalLabel(string $status): string
    {
        $map = [
            'approved' => __('Approved', 'proofment-website-client-feedback'),
            'approved_with_changes' => __('Approved with changes', 'proofment-website-client-feedback'),
            'needs_work' => __('Needs work', 'proofment-website-client-feedback'),
        ];

        return $map[$status] ?? ucfirst(str_replace('_', ' ', $status));
    }
}
