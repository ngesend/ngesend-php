<?php

declare(strict_types=1);

namespace Ngesend;

use InvalidArgumentException;
use Ngesend\Exceptions\NgesendException;
use Ngesend\Http\TimeoutTransportException;
use Ngesend\Http\Transporter;
use Ngesend\Resources\ApiKeys;
use Ngesend\Resources\Batch;
use Ngesend\Resources\Domains;
use Ngesend\Resources\Emails;
use Ngesend\Resources\Templates;
use Ngesend\Resources\WebhooksResource;
use Throwable;

final class Ngesend
{
    public const DEFAULT_BASE_URL = 'https://api.ngesend.dev';
    public const SDK_VERSION = '0.1.1';
    public const DEFAULT_TIMEOUT = 30.0;
    private const MAX_ERROR_MESSAGE_BYTES = 1024;

    private string $apiKey;
    private string $baseUrl;
    /** @var array<string, string> */
    private array $defaultHeaders;
    private float $timeout;
    private bool $throwOnError;
    /** @var callable(string, string, array<string, string>, ?string, float): array{0: int, 1: array<string, string>, 2: string} */
    private $transport;

    public readonly Emails $emails;
    public readonly Batch $batch;
    public readonly Domains $domains;
    public readonly ApiKeys $apiKeys;
    public readonly ApiKeys $api_keys;
    public readonly WebhooksResource $webhooks;
    public readonly Templates $templates;

    /**
     * @param array{
     *     baseUrl?: string,
     *     base_url?: string,
     *     headers?: array<string, string>,
     *     timeout?: float|int,
     *     throwOnError?: bool,
     *     throw_on_error?: bool,
     *     transport?: callable(string, string, array<string, string>, ?string, float): array{0: int, 1: array<string, string>, 2: string}
     * } $options
     */
    public function __construct(?string $apiKey = null, array $options = [])
    {
        if (is_string($apiKey) && preg_match('/[\r\n\0]/', $apiKey) === 1) {
            throw new InvalidArgumentException('Invalid characters in ngesend API key.');
        }

        $resolvedKey = self::nonEmptyString($apiKey)
            ?? self::readEnv('NGESEND_API_KEY')
            ?? self::readEnv('RESEND_API_KEY');

        if ($resolvedKey === null) {
            throw new InvalidArgumentException(
                'Missing ngesend API key. Pass it to `Ngesend::client("ngs_live_...")` or set the `NGESEND_API_KEY` environment variable.'
            );
        }

        if (preg_match('/[\r\n\0]/', $resolvedKey) === 1) {
            throw new InvalidArgumentException('Invalid characters in ngesend API key.');
        }

        $rawBaseOption = $options['baseUrl'] ?? $options['base_url'] ?? null;
        if (is_string($rawBaseOption) && preg_match('/[\r\n\0]/', $rawBaseOption) === 1) {
            throw new InvalidArgumentException(
                'Invalid baseUrl. Must be an absolute http:// or https:// URL.'
            );
        }

        $rawBase = self::nonEmptyString($rawBaseOption)
            ?? self::readEnv('NGESEND_BASE_URL')
            ?? self::DEFAULT_BASE_URL;

        $this->apiKey = $resolvedKey;
        $this->baseUrl = Transporter::validateBaseUrl($rawBase);

        $cleanDefaults = [];
        if (isset($options['headers']) && is_array($options['headers'])) {
            foreach ($options['headers'] as $hKey => $hVal) {
                $hName = (string) $hKey;
                $hStr = (string) $hVal;
                Transporter::assertSafeHeader($hName, $hStr);
                $trimmedName = trim($hName);
                if (strtolower($trimmedName) !== 'authorization') {
                    $cleanDefaults[$trimmedName] = $hStr;
                }
            }
        }
        $this->defaultHeaders = $cleanDefaults;

        $rawTimeout = $options['timeout'] ?? self::DEFAULT_TIMEOUT;
        $this->timeout = (is_int($rawTimeout) || is_float($rawTimeout)) && $rawTimeout > 0
            ? (float) $rawTimeout
            : self::DEFAULT_TIMEOUT;

        $rawThrow = $options['throwOnError'] ?? $options['throw_on_error'] ?? true;
        $this->throwOnError = (bool) $rawThrow;

        if (isset($options['transport'])) {
            if (!is_callable($options['transport'])) {
                throw new InvalidArgumentException('Option `transport` must be a valid callable.');
            }
            $this->transport = $options['transport'];
        } else {
            $this->transport = [Transporter::class, 'sendCurl'];
        }

        $this->emails = new Emails($this);
        $this->batch = new Batch($this);
        $this->domains = new Domains($this);
        $this->apiKeys = new ApiKeys($this);
        $this->api_keys = $this->apiKeys;
        $this->webhooks = new WebhooksResource($this);
        $this->templates = new Templates($this);
    }

    /**
     * Static factory helper (`Ngesend::client('ngs_live_...')`).
     *
     * @param array<string, mixed> $options
     */
    public static function client(?string $apiKey = null, array $options = []): self
    {
        return new self($apiKey, $options);
    }

    public function emails(): Emails
    {
        return $this->emails;
    }

    public function batch(): Batch
    {
        return $this->batch;
    }

    public function domains(): Domains
    {
        return $this->domains;
    }

    public function apiKeys(): ApiKeys
    {
        return $this->apiKeys;
    }

    public function webhooks(): WebhooksResource
    {
        return $this->webhooks;
    }

    public function templates(): Templates
    {
        return $this->templates;
    }

    /**
     * Encodes a single URL path segment safely and rejects path-traversal tokens.
     */
    public static function encodePathSegment(string $id, string $label): string
    {
        if (preg_match('/[\r\n\0]/', $id) === 1) {
            throw new InvalidArgumentException("Invalid {$label}");
        }
        $trimmed = trim($id);
        if ($trimmed === '') {
            throw new InvalidArgumentException("{$label} is required");
        }
        if ($trimmed === '.' || $trimmed === '..' || preg_match('/[\/\\\\]/', $trimmed) === 1) {
            throw new InvalidArgumentException("Invalid {$label}");
        }
        return rawurlencode($trimmed);
    }

    /**
     * Executes an authenticated JSON request against the ngesend API.
     *
     * @param array<string, mixed>|null $body
     * @param array{
     *     idempotencyKey?: string,
     *     idempotency_key?: string,
     *     headers?: array<string, string>,
     *     timeout?: float|int
     * } $options
     * @return array<string, mixed>
     */
    public function request(string $method, string $path, ?array $body = null, array $options = []): array
    {
        $normalizedPath = str_starts_with($path, '/') ? $path : '/' . $path;
        $url = $this->baseUrl . $normalizedPath;

        $headers = [
            'Accept' => 'application/json',
            'User-Agent' => 'ngesend-php/' . self::SDK_VERSION,
        ];

        foreach ($this->defaultHeaders as $k => $v) {
            if (strtolower($k) !== 'authorization') {
                $headers[$k] = $v;
            }
        }

        if (isset($options['headers']) && is_array($options['headers'])) {
            foreach ($options['headers'] as $k => $v) {
                $hName = (string) $k;
                $hVal = (string) $v;
                Transporter::assertSafeHeader($hName, $hVal);
                $trimmedName = trim($hName);
                if (strtolower($trimmedName) !== 'authorization') {
                    $headers[$trimmedName] = $hVal;
                }
            }
        }

        $headers['Authorization'] = 'Bearer ' . $this->apiKey;

        $idempotencyKey = self::nonEmptyString($options['idempotencyKey'] ?? $options['idempotency_key'] ?? null);
        if ($idempotencyKey !== null) {
            Transporter::assertSafeHeader('Idempotency-Key', $idempotencyKey);
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        $encodedBody = null;
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            $encodedBody = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        }

        $rawOptTimeout = $options['timeout'] ?? null;
        $effectiveTimeout = (is_int($rawOptTimeout) || is_float($rawOptTimeout)) && $rawOptTimeout > 0
            ? (float) $rawOptTimeout
            : $this->timeout;

        try {
            [$status, $respHeaders, $rawText] = ($this->transport)(
                strtoupper($method),
                $url,
                $headers,
                $encodedBody,
                $effectiveTimeout
            );
            return $this->handleResponse((int) $status, $respHeaders, (string) $rawText);
        } catch (NgesendException $exc) {
            throw $exc;
        } catch (InvalidArgumentException $exc) {
            throw $exc;
        } catch (Throwable $exc) {
            return $this->handleTransportException($exc);
        }
    }

    /**
     * @param array<string, string> $respHeaders
     * @return array<string, mixed>
     */
    private function handleResponse(int $status, array $respHeaders, string $rawText): array
    {
        $parsed = null;
        if ($rawText !== '') {
            $decoded = json_decode($rawText, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $parsed = $decoded;
            }
        }

        if ($status < 200 || $status >= 300) {
            $retryHeader = self::lookupHeaderCaseInsensitive($respHeaders, 'retry-after');
            $retryAfter = null;
            if ($retryHeader !== null) {
                $trimmedRetry = trim($retryHeader);
                if (preg_match('/\A[0-9]+\z/', $trimmedRetry) === 1) {
                    $retryAfter = (int) $trimmedRetry;
                }
            }

            $message = "Request failed with status {$status}";
            if (is_array($parsed) && isset($parsed['message']) && is_string($parsed['message']) && trim($parsed['message']) !== '') {
                $message = $parsed['message'];
            } elseif (trim($rawText) !== '') {
                $trimmedRaw = trim($rawText);
                if (strlen($trimmedRaw) > self::MAX_ERROR_MESSAGE_BYTES) {
                    $message = substr($trimmedRaw, 0, self::MAX_ERROR_MESSAGE_BYTES) . '... (truncated)';
                } else {
                    $message = $trimmedRaw;
                }
            }

            $errPayload = [
                'name' => NgesendException::statusToErrorName($status),
                'message' => $message,
                'status_code' => $status,
            ];
            if ($retryAfter !== null) {
                $errPayload['retry_after'] = $retryAfter;
            }

            if ($this->throwOnError) {
                throw new NgesendException($errPayload);
            }

            return ['data' => null, 'error' => $errPayload];
        }

        $resultData = is_array($parsed) ? $parsed : [];
        if ($this->throwOnError) {
            return $resultData;
        }

        return ['data' => $resultData, 'error' => null];
    }

    /**
     * @return array<string, mixed>
     */
    private function handleTransportException(Throwable $exc): array
    {
        $isTimeout = $exc instanceof TimeoutTransportException;
        $errPayload = [
            'name' => $isTimeout ? 'timeout_error' : 'network_error',
            'message' => $exc->getMessage() !== '' ? $exc->getMessage() : 'Network request to ngesend failed',
            'status_code' => 0,
        ];

        if ($this->throwOnError) {
            throw new NgesendException($errPayload, $exc);
        }

        return ['data' => null, 'error' => $errPayload];
    }

    /**
     * @param array<string, string> $headers
     */
    private static function lookupHeaderCaseInsensitive(array $headers, string $target): ?string
    {
        $lower = strtolower($target);
        foreach ($headers as $key => $val) {
            if (strtolower((string) $key) === $lower) {
                return (string) $val;
            }
        }
        return null;
    }

    private static function readEnv(string $name): ?string
    {
        $candidates = [
            $_ENV[$name] ?? null,
            $_SERVER[$name] ?? null,
        ];
        $fromGetenv = getenv($name);
        if (is_string($fromGetenv)) {
            $candidates[] = $fromGetenv;
        }

        foreach ($candidates as $val) {
            $clean = self::nonEmptyString($val);
            if ($clean !== null) {
                return $clean;
            }
        }
        return null;
    }

    private static function nonEmptyString(mixed $val): ?string
    {
        if (!is_string($val)) {
            return null;
        }
        $trimmed = trim($val);
        return $trimmed !== '' ? $trimmed : null;
    }
}
