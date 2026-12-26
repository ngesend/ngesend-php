<?php

declare(strict_types=1);

namespace Ngesend\Resources;

use InvalidArgumentException;
use Ngesend\Ngesend;

final class Templates
{
    public function __construct(private readonly Ngesend $client)
    {
    }

    /**
     * Create a reusable email template with `{{variable}}` placeholders (`POST /v1/templates`).
     * Requires `FULL_ACCESS`.
     *
     * @param array{
     *     name?: string,
     *     subject?: string,
     *     html?: string,
     *     text?: string,
     *     htmlBody?: string,
     *     textBody?: string,
     *     html_body?: string,
     *     text_body?: string
     * } $payload
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function create(array $payload, array $options = []): array
    {
        return $this->client->request(
            'POST',
            '/v1/templates',
            self::serializeUpsertPayload($payload),
            $options
        );
    }

    /**
     * List templates in the workspace (`GET /v1/templates`). Requires `FULL_ACCESS`.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function list(array $options = []): array
    {
        return $this->client->request('GET', '/v1/templates', null, $options);
    }

    /**
     * Retrieve a template by ID (`GET /v1/templates/{id}`). Requires `FULL_ACCESS`.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function get(string $id, array $options = []): array
    {
        $safeId = Ngesend::encodePathSegment($id, 'Template ID');
        return $this->client->request('GET', "/v1/templates/{$safeId}", null, $options);
    }

    /**
     * Update an existing template (`PATCH /v1/templates/{id}`). Requires `FULL_ACCESS`.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function update(string $id, array $payload, array $options = []): array
    {
        $safeId = Ngesend::encodePathSegment($id, 'Template ID');
        return $this->client->request(
            'PATCH',
            "/v1/templates/{$safeId}",
            self::serializeUpsertPayload($payload),
            $options
        );
    }

    /**
     * Delete a template (`DELETE /v1/templates/{id}`). Requires `FULL_ACCESS`.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function remove(string $id, array $options = []): array
    {
        $safeId = Ngesend::encodePathSegment($id, 'Template ID');
        return $this->client->request('DELETE', "/v1/templates/{$safeId}", null, $options);
    }

    /**
     * Alias for `templates->remove($id)`.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function delete(string $id, array $options = []): array
    {
        return $this->remove($id, $options);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{name: string, subject: string, html_body: string, text_body: string}
     */
    private static function serializeUpsertPayload(array $payload): array
    {
        $name = isset($payload['name']) && is_string($payload['name']) ? trim($payload['name']) : '';
        if ($name === '') {
            throw new InvalidArgumentException('Template `name` is required');
        }
        $subject = isset($payload['subject']) && is_string($payload['subject']) ? trim($payload['subject']) : '';
        if ($subject === '') {
            throw new InvalidArgumentException('Template `subject` is required');
        }

        $htmlBody = (string) ($payload['html_body'] ?? $payload['htmlBody'] ?? $payload['html'] ?? '');
        $textBody = (string) ($payload['text_body'] ?? $payload['textBody'] ?? $payload['text'] ?? '');

        return [
            'name' => $name,
            'subject' => $subject,
            'html_body' => $htmlBody,
            'text_body' => $textBody,
        ];
    }
}
