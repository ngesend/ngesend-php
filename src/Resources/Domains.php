<?php

declare(strict_types=1);

namespace Ngesend\Resources;

use InvalidArgumentException;
use Ngesend\Ngesend;

final class Domains
{
    public function __construct(private readonly Ngesend $client)
    {
    }

    /**
     * Register a sender domain (`POST /v1/domains`). Requires `FULL_ACCESS`.
     *
     * @param array{domain_name?: string, domainName?: string, name?: string, region?: string} $payload
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function create(array $payload, array $options = []): array
    {
        $domainName = trim((string) ($payload['domain_name'] ?? $payload['domainName'] ?? $payload['name'] ?? ''));
        if ($domainName === '') {
            throw new InvalidArgumentException('`domain_name` (or `domainName` / `name`) is required');
        }

        $body = ['domain_name' => $domainName];
        if (isset($payload['region']) && is_string($payload['region']) && trim($payload['region']) !== '') {
            $body['region'] = trim($payload['region']);
        }

        return $this->client->request('POST', '/v1/domains', $body, $options);
    }

    /**
     * List workspace domains (`GET /v1/domains`). Requires `FULL_ACCESS`.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function list(array $options = []): array
    {
        return $this->client->request('GET', '/v1/domains', null, $options);
    }

    /**
     * Retrieve domain details & DNS verification status (`GET /v1/domains/{id}`). Requires `FULL_ACCESS`.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function get(string $id, array $options = []): array
    {
        $safeId = Ngesend::encodePathSegment($id, 'Domain ID');
        return $this->client->request('GET', "/v1/domains/{$safeId}", null, $options);
    }

    /**
     * Trigger live DNS verification for a domain (`POST /v1/domains/{id}/verify`). Requires `FULL_ACCESS`.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function verify(string $id, array $options = []): array
    {
        $safeId = Ngesend::encodePathSegment($id, 'Domain ID');
        return $this->client->request('POST', "/v1/domains/{$safeId}/verify", null, $options);
    }

    /**
     * Delete a domain from the workspace (`DELETE /v1/domains/{id}`). Requires `FULL_ACCESS`.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function remove(string $id, array $options = []): array
    {
        $safeId = Ngesend::encodePathSegment($id, 'Domain ID');
        return $this->client->request('DELETE', "/v1/domains/{$safeId}", null, $options);
    }

    /**
     * Alias for `domains->remove($id)`.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function delete(string $id, array $options = []): array
    {
        return $this->remove($id, $options);
    }
}
