<?php

declare(strict_types=1);

namespace Ngesend\Exceptions;

use RuntimeException;
use Throwable;

final class NgesendException extends RuntimeException
{
    public readonly string $errorName;
    public readonly int $statusCode;
    public readonly ?int $retryAfter;

    /**
     * @param array{name?: string, message?: string, status_code?: int, statusCode?: int, retry_after?: int|null, retryAfter?: int|null} $payload
     */
    public function __construct(array $payload, ?Throwable $previous = null)
    {
        $this->errorName = (string) ($payload['name'] ?? 'api_error');
        $message = (string) ($payload['message'] ?? 'Request to ngesend failed');
        $this->statusCode = (int) ($payload['status_code'] ?? $payload['statusCode'] ?? 0);

        $retry = $payload['retry_after'] ?? $payload['retryAfter'] ?? null;
        $this->retryAfter = is_int($retry) && $retry >= 0 ? $retry : null;

        parent::__construct($message, $this->statusCode, $previous);
    }

    public static function statusToErrorName(int $status): string
    {
        return match ($status) {
            400 => 'validation_error',
            401 => 'authentication_error',
            402 => 'quota_exhausted',
            403 => 'forbidden_error',
            404 => 'not_found',
            409 => 'idempotency_conflict',
            422 => 'unprocessable_entity',
            429 => 'rate_limit_exceeded',
            default => $status >= 500 ? 'internal_server_error' : 'api_error',
        };
    }

    /**
     * @return array{name: string, message: string, status_code: int, retry_after?: int}
     */
    public function toArray(): array
    {
        $out = [
            'name' => $this->errorName,
            'message' => $this->getMessage(),
            'status_code' => $this->statusCode,
        ];

        if ($this->retryAfter !== null) {
            $out['retry_after'] = $this->retryAfter;
        }

        return $out;
    }
}
