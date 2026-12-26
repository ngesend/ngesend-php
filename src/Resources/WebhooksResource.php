<?php

declare(strict_types=1);

namespace Ngesend\Resources;

use InvalidArgumentException;
use Ngesend\Ngesend;
use Ngesend\Webhooks;

final class WebhooksResource
{
    public function __construct(private readonly Ngesend $client)
    {
    }

    /**
     * Register a webhook endpoint (`POST /v1/webhooks`). Requires `FULL_ACCESS`.
     *
     * @param array{url?: string, events?: list<string>} $payload
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function create(array $payload, array $options = []): array
    {
        $url = isset($payload['url']) && is_string($payload['url']) ? trim($payload['url']) : '';
        if ($url === '') {
            throw new InvalidArgumentException('Webhook `url` is required');
        }
        $events = isset($payload['events']) && is_array($payload['events']) ? array_values($payload['events']) : [];
        if ($events === []) {
            throw new InvalidArgumentException('Webhook `events` array cannot be empty');
        }

        return $this->client->request(
            'POST',
            '/v1/webhooks',
            ['url' => $url, 'events' => $events],
            $options
        );
    }

    /**
     * List registered webhooks (`GET /v1/webhooks`). Requires `FULL_ACCESS`.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function list(array $options = []): array
    {
        return $this->client->request('GET', '/v1/webhooks', null, $options);
    }

    /**
     * Get a webhook by ID (`GET /v1/webhooks/{id}`). Requires `FULL_ACCESS`.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function get(string $id, array $options = []): array
    {
        $safeId = Ngesend::encodePathSegment($id, 'Webhook ID');
        return $this->client->request('GET', "/v1/webhooks/{$safeId}", null, $options);
    }

    /**
     * Enable or disable a webhook (`PATCH /v1/webhooks/{id}`). Requires `FULL_ACCESS`.
     *
     * @param array{status?: string} $payload
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function update(string $id, array $payload, array $options = []): array
    {
        $safeId = Ngesend::encodePathSegment($id, 'Webhook ID');
        $status = isset($payload['status']) && is_string($payload['status']) ? trim($payload['status']) : '';
        if ($status === '') {
            throw new InvalidArgumentException('Webhook `status` is required');
        }

        return $this->client->request(
            'PATCH',
            "/v1/webhooks/{$safeId}",
            ['status' => $status],
            $options
        );
    }

    /**
     * Delete a webhook (`DELETE /v1/webhooks/{id}`). Requires `FULL_ACCESS`.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function remove(string $id, array $options = []): array
    {
        $safeId = Ngesend::encodePathSegment($id, 'Webhook ID');
        return $this->client->request('DELETE', "/v1/webhooks/{$safeId}", null, $options);
    }

    /**
     * Alias for `webhooks->remove($id)`.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function delete(string $id, array $options = []): array
    {
        return $this->remove($id, $options);
    }

    /**
     * Verify an incoming ngesend webhook `HMAC-SHA256` signature in constant time.
     *
     * @param array<string, mixed>|object $headers
     * @param array{toleranceSeconds?: int, tolerance_seconds?: int, nowSeconds?: int, now_seconds?: int} $options
     */
    public function verify(
        string $rawBody,
        array|object $headers,
        string $secret,
        array $options = []
    ): bool {
        $tolerance = (int) ($options['toleranceSeconds'] ?? $options['tolerance_seconds'] ?? Webhooks::DEFAULT_TOLERANCE_SECONDS);
        $now = $options['nowSeconds'] ?? $options['now_seconds'] ?? null;
        return Webhooks::verifySignature(
            $rawBody,
            $headers,
            $secret,
            $tolerance,
            is_int($now) ? $now : null
        );
    }

    /**
     * Verify signature and parse the raw JSON body into an associative array.
     *
     * @param array<string, mixed>|object $headers
     * @param array{toleranceSeconds?: int, tolerance_seconds?: int, nowSeconds?: int, now_seconds?: int} $options
     * @return array<string, mixed>
     */
    public function constructEvent(
        string $rawBody,
        array|object $headers,
        string $secret,
        array $options = []
    ): array {
        $tolerance = (int) ($options['toleranceSeconds'] ?? $options['tolerance_seconds'] ?? Webhooks::DEFAULT_TOLERANCE_SECONDS);
        $now = $options['nowSeconds'] ?? $options['now_seconds'] ?? null;
        return Webhooks::constructEvent(
            $rawBody,
            $headers,
            $secret,
            $tolerance,
            is_int($now) ? $now : null
        );
    }
}
