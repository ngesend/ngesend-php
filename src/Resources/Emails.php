<?php

declare(strict_types=1);

namespace Ngesend\Resources;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use Ngesend\Ngesend;

final class Emails
{
    public function __construct(private readonly Ngesend $client)
    {
    }

    /**
     * Queue a transactional email (`POST /v1/emails`).
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function send(array $payload, array $options = []): array
    {
        return $this->client->request(
            'POST',
            '/v1/emails',
            self::serializeSendPayload($payload),
            $options
        );
    }

    /**
     * Retrieve a single email by ID (`GET /v1/emails/{id}`). Requires `FULL_ACCESS`.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function get(string $id, array $options = []): array
    {
        $safeId = Ngesend::encodePathSegment($id, 'Email ID');
        return $this->client->request('GET', "/v1/emails/{$safeId}", null, $options);
    }

    /**
     * List recent emails in the workspace (`GET /v1/emails`). Requires `FULL_ACCESS`.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function list(array $options = []): array
    {
        return $this->client->request('GET', '/v1/emails', null, $options);
    }

    /**
     * Reschedule a scheduled email (`PATCH /v1/emails/{id}`). Requires `FULL_ACCESS`.
     *
     * @param array{scheduled_at?: string|DateTimeInterface, scheduledAt?: string|DateTimeInterface} $payload
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function update(string $id, array $payload, array $options = []): array
    {
        $safeId = Ngesend::encodePathSegment($id, 'Email ID');
        $rawScheduled = $payload['scheduled_at'] ?? $payload['scheduledAt'] ?? null;
        $scheduledAt = self::normalizeDateTime($rawScheduled);

        if ($scheduledAt === null || trim($scheduledAt) === '') {
            throw new InvalidArgumentException('`scheduled_at` (or `scheduledAt`) is required when updating an email');
        }

        return $this->client->request(
            'PATCH',
            "/v1/emails/{$safeId}",
            ['scheduled_at' => $scheduledAt],
            $options
        );
    }

    /**
     * Cancel a scheduled email before sending (`POST /v1/emails/{id}/cancel`). Requires `FULL_ACCESS`.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function cancel(string $id, array $options = []): array
    {
        $safeId = Ngesend::encodePathSegment($id, 'Email ID');
        return $this->client->request('POST', "/v1/emails/{$safeId}/cancel", null, $options);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function serializeSendPayload(array $input): array
    {
        $sender = $input['from'] ?? null;
        if (!is_string($sender) || trim($sender) === '') {
            throw new InvalidArgumentException('`from` is required when sending an email');
        }

        $recipient = $input['to'] ?? null;
        if (is_string($recipient)) {
            if (trim($recipient) === '') {
                throw new InvalidArgumentException('`to` is required when sending an email');
            }
        } elseif (is_array($recipient)) {
            if ($recipient === []) {
                throw new InvalidArgumentException('`to` cannot be an empty array when sending an email');
            }
            foreach ($recipient as $addr) {
                if (!is_string($addr) || trim($addr) === '') {
                    throw new InvalidArgumentException('Each recipient in `to` must be a non-empty string');
                }
            }
            $recipient = array_values($recipient);
        } else {
            throw new InvalidArgumentException('`to` is required when sending an email');
        }

        $replyTo = $input['reply_to'] ?? $input['replyTo'] ?? null;
        $templateId = $input['template_id'] ?? $input['templateId'] ?? null;
        $scheduledAt = self::normalizeDateTime($input['scheduled_at'] ?? $input['scheduledAt'] ?? null);
        $attachments = isset($input['attachments']) && is_array($input['attachments'])
            ? self::normalizeAttachments($input['attachments'])
            : null;

        $out = [
            'from' => $sender,
            'to' => $recipient,
        ];

        if (isset($input['cc'])) {
            $out['cc'] = is_array($input['cc']) ? array_values($input['cc']) : $input['cc'];
        }
        if (isset($input['bcc'])) {
            $out['bcc'] = is_array($input['bcc']) ? array_values($input['bcc']) : $input['bcc'];
        }
        if ($replyTo !== null) {
            $out['reply_to'] = is_array($replyTo) ? array_values($replyTo) : $replyTo;
        }
        if (isset($input['subject'])) {
            $out['subject'] = (string) $input['subject'];
        }
        if (isset($input['html'])) {
            $out['html'] = (string) $input['html'];
        }
        if (isset($input['text'])) {
            $out['text'] = (string) $input['text'];
        }
        if ($templateId !== null) {
            $out['template_id'] = (string) $templateId;
        }
        if (isset($input['variables']) && is_array($input['variables'])) {
            $out['variables'] = $input['variables'] === [] ? (object) [] : $input['variables'];
        }
        if (isset($input['template']) && is_array($input['template'])) {
            $tpl = $input['template'];
            if (isset($tpl['variables']) && is_array($tpl['variables']) && $tpl['variables'] === []) {
                $tpl['variables'] = (object) [];
            }
            $out['template'] = $tpl;
        }
        if ($attachments !== null) {
            $out['attachments'] = $attachments;
        }
        if ($scheduledAt !== null) {
            $out['scheduled_at'] = $scheduledAt;
        }

        return $out;
    }

    public static function normalizeDateTime(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value)
                ->setTimezone(new DateTimeZone('UTC'))
                ->format('Y-m-d\TH:i:s\Z');
        }
        if (is_string($value)) {
            return $value;
        }
        throw new InvalidArgumentException('Timestamp value must be an RFC3339 string or DateTimeInterface');
    }

    /**
     * @param array<int, mixed> $items
     * @return list<array<string, string>>
     */
    private static function normalizeAttachments(array $items): array
    {
        $normalized = [];
        foreach ($items as $att) {
            if (!is_array($att)) {
                throw new InvalidArgumentException('Each attachment must be an associative array');
            }
            $filename = isset($att['filename']) && is_string($att['filename']) ? trim($att['filename']) : '';
            if ($filename === '') {
                throw new InvalidArgumentException('Attachment `filename` is required');
            }

            if (array_key_exists('raw_content', $att)) {
                if (!is_string($att['raw_content'])) {
                    throw new InvalidArgumentException('Attachment `raw_content` must be a string');
                }
                $encoded = base64_encode($att['raw_content']);
            } else {
                if (!isset($att['content']) || !is_string($att['content'])) {
                    throw new InvalidArgumentException('Attachment `content` (or `raw_content`) must be a string');
                }
                $rawContent = $att['content'];
                if (($att['encoding'] ?? null) === 'raw') {
                    $encoded = base64_encode($rawContent);
                } elseif (self::isStrictBase64($rawContent)) {
                    $encoded = str_replace(["\r", "\n"], '', $rawContent);
                } else {
                    $encoded = base64_encode($rawContent);
                }
            }

            $entry = [
                'filename' => $filename,
                'content' => $encoded,
            ];

            $contentType = $att['content_type'] ?? $att['contentType'] ?? null;
            if (is_string($contentType) && trim($contentType) !== '') {
                $entry['content_type'] = trim($contentType);
            }

            $normalized[] = $entry;
        }

        return $normalized;
    }

    private static function isStrictBase64(string $value): bool
    {
        if ($value === '') {
            return true;
        }
        $stripped = str_replace(["\r", "\n"], '', $value);
        if ($stripped === '' || strlen($stripped) % 4 !== 0) {
            return false;
        }
        if (preg_match('/\A[A-Za-z0-9+\/]+={0,2}\z/', $stripped) !== 1) {
            return false;
        }
        return base64_decode($stripped, true) !== false;
    }
}
