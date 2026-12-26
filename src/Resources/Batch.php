<?php

declare(strict_types=1);

namespace Ngesend\Resources;

use InvalidArgumentException;
use Ngesend\Ngesend;

final class Batch
{
    public function __construct(private readonly Ngesend $client)
    {
    }

    /**
     * Queue up to 100 distinct emails atomically in one HTTP request (`POST /v1/emails/batch`).
     *
     * @param array<int, array<string, mixed>> $emails
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function send(array $emails, array $options = []): array
    {
        if ($emails === []) {
            throw new InvalidArgumentException('Batch `emails` array cannot be empty');
        }

        $serialized = [];
        foreach ($emails as $item) {
            if (!is_array($item)) {
                throw new InvalidArgumentException('Each item in batch `emails` must be an associative array');
            }
            $serialized[] = Emails::serializeSendPayload($item);
        }

        return $this->client->request(
            'POST',
            '/v1/emails/batch',
            ['emails' => $serialized],
            $options
        );
    }
}
