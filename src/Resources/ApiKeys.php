<?php

declare(strict_types=1);

namespace Ngesend\Resources;

use InvalidArgumentException;
use Ngesend\Ngesend;

final class ApiKeys
{
    public function __construct(private readonly Ngesend $client)
    {
    }

    /**
     * Create a new API key (`POST /v1/api-keys`). Requires `FULL_ACCESS`.
     *
     * @param array{
     *     name?: string,
     *     permission?: string,
     *     environment?: string,
     *     domain_id?: string,
     *     domainId?: string,
     *     quota_id?: string,
     *     quotaId?: string
     * } $payload
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function create(array $payload, array $options = []): array
    {
        $name = isset($payload['name']) && is_string($payload['name']) ? trim($payload['name']) : '';
        if ($name === '') {
            throw new InvalidArgumentException('API key `name` is required');
        }

        $body = ['name' => $name];
        if (isset($payload['permission']) && is_string($payload['permission']) && trim($payload['permission']) !== '') {
            $body['permission'] = trim($payload['permission']);
        }
        if (isset($payload['environment']) && is_string($payload['environment']) && trim($payload['environment']) !== '') {
            $body['environment'] = trim($payload['environment']);
        }

        $domainId = $payload['domain_id'] ?? $payload['domainId'] ?? null;
        if (is_string($domainId) && trim($domainId) !== '') {
            $body['domain_id'] = trim($domainId);
        }

        $quotaId = $payload['quota_id'] ?? $payload['quotaId'] ?? null;
        if (is_string($quotaId) && trim($quotaId) !== '') {
            $body['quota_id'] = trim($quotaId);
        }

        return $this->client->request('POST', '/v1/api-keys', $body, $options);
    }

    /**
     * List active API keys (`GET /v1/api-keys`). Requires `FULL_ACCESS`.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function list(array $options = []): array
    {
        return $this->client->request('GET', '/v1/api-keys', null, $options);
    }

    /**
     * Revoke an API key (`DELETE /v1/api-keys/{id}`). Requires `FULL_ACCESS`.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function remove(string $id, array $options = []): array
    {
        $safeId = Ngesend::encodePathSegment($id, 'API key ID');
        return $this->client->request('DELETE', "/v1/api-keys/{$safeId}", null, $options);
    }

    /**
     * Alias for `apiKeys->remove($id)`.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function delete(string $id, array $options = []): array
    {
        return $this->remove($id, $options);
    }
}
