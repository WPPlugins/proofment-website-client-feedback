<?php
/**
 * Email transport wrapper.
 *
 * @package ProofmentWebsiteClientFeedback
 */

namespace Herospace\ProofmentWebsiteClientFeedback\Email;

use Herospace\ProofmentWebsiteClientFeedback\Database\Repository;
use Herospace\ProofmentWebsiteClientFeedback\Security\Sanitizer;

if (!defined('ABSPATH')) {
    exit;
}

class Mailer
{
    private Repository $repository;
    private array $last_result = [];

    public function __construct()
    {
        $this->repository = new Repository();
    }

    public function send(array $message): bool
    {
        $normalized = $this->normalize($message);
        $event = sanitize_key((string) ($normalized['event'] ?? 'notification'));
        $session_id = absint($normalized['session_id'] ?? 0) ?: null;
        $object_id = absint($normalized['object_id'] ?? 0) ?: null;
        $object_type = isset($normalized['object_type']) ? sanitize_key((string) $normalized['object_type']) : 'notification';
        $context = is_array($normalized['context'] ?? null) ? $normalized['context'] : [];

        if (!$normalized['to']) {
            $this->last_result = [
                'sent' => false,
                'reason' => 'no_recipients',
                'error' => '',
                'recipient_count' => 0,
                'event' => $event,
            ];
            $this->log('notification_skipped', 'Notification skipped because no valid recipients were available.', $session_id, $object_type, $object_id, $context + [
                'event' => $event,
                'reason' => 'no_recipients',
            ]);
            return false;
        }

        $preflight = apply_filters('proofment_website_client_feedback_pre_send_email', null, $normalized);
        if (is_bool($preflight)) {
            $this->last_result = [
                'sent' => $preflight,
                'reason' => $preflight ? 'custom_transport' : 'custom_transport_failed',
                'error' => '',
                'recipient_count' => count($normalized['to']),
                'event' => $event,
            ];
            $this->log(
                $preflight ? 'notification_sent' : 'notification_failed',
                $preflight ? 'Notification sent via custom transport.' : 'Notification failed via custom transport.',
                $session_id,
                $object_type,
                $object_id,
                $context + ['event' => $event, 'transport' => 'custom']
            );
            return $preflight;
        }

        $failure_message = '';
        $failure_hook = static function ($error) use (&$failure_message): void {
            if ($error instanceof \WP_Error) {
                $failure_message = implode(' | ', array_map('sanitize_text_field', $error->get_error_messages()));
            }
        };

        add_action('wp_mail_failed', $failure_hook, 10, 1);
        $result = wp_mail(
            $normalized['to'],
            $normalized['subject'],
            $normalized['message'],
            $normalized['headers'],
            $normalized['attachments']
        );
        remove_action('wp_mail_failed', $failure_hook, 10);

        $this->last_result = [
            'sent' => (bool) $result,
            'reason' => $result ? 'wp_mail' : 'wp_mail_failed',
            'error' => $failure_message,
            'recipient_count' => count($normalized['to']),
            'event' => $event,
        ];

        $this->log(
            $result ? 'notification_sent' : 'notification_failed',
            $result ? 'Notification sent.' : 'Notification failed to send.',
            $session_id,
            $object_type,
            $object_id,
            $context + [
                'event' => $event,
                'transport' => 'wp_mail',
                'recipient_count' => count($normalized['to']),
                'error' => $failure_message,
            ]
        );

        return (bool) $result;
    }

    public function last_result(): array
    {
        return $this->last_result;
    }

    private function normalize(array $message): array
    {
        $message = apply_filters('proofment_website_client_feedback_email_message', $message);
        $recipients = $message['to'] ?? [];
        if (!is_array($recipients)) {
            $recipients = [$recipients];
        }

        $recipients = array_values(array_filter(array_map('sanitize_email', $recipients), 'is_email'));
        $headers = $message['headers'] ?? [];
        $attachments = $message['attachments'] ?? [];

        return [
            'to' => $recipients,
            'subject' => Sanitizer::email_line((string) ($message['subject'] ?? '')),
            'message' => (string) ($message['message'] ?? ''),
            'headers' => is_array($headers) ? $headers : [(string) $headers],
            'attachments' => is_array($attachments) ? $attachments : [(string) $attachments],
            'event' => (string) ($message['event'] ?? ''),
            'session_id' => absint($message['session_id'] ?? 0),
            'object_type' => (string) ($message['object_type'] ?? 'notification'),
            'object_id' => absint($message['object_id'] ?? 0),
            'context' => is_array($message['context'] ?? null) ? $message['context'] : [],
        ];
    }

    private function log(string $activity_type, string $message, ?int $session_id, ?string $object_type, ?int $object_id, array $context): void
    {
        $this->repository->log_activity(
            $session_id,
            'system',
            null,
            $activity_type,
            $object_type,
            $object_id,
            $message,
            $context
        );
    }
}
