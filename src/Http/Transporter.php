<?php

declare(strict_types=1);

namespace Ngesend\Http;

use InvalidArgumentException;
use RuntimeException;

final class Transporter
{
    private const MAX_RESPONSE_BODY_BYTES = 16 * 1024 * 1024; // 16 MiB safety cap

    /**
     * Validates that an absolute HTTP/HTTPS base URL has a valid scheme and host,
     * has no embedded credentials, query string, or fragment, and strips trailing slashes.
     */
    public static function validateBaseUrl(string $rawUrl, bool $allowQueryAndFragment = false): string
    {
        if (preg_match('/[\r\n\0]/', $rawUrl) === 1) {
            throw new InvalidArgumentException(
                'Invalid baseUrl. Must be an absolute http:// or https:// URL.'
            );
        }

        $trimmed = trim($rawUrl);
        if ($trimmed === '') {
            throw new InvalidArgumentException(
                'Invalid baseUrl. Must be an absolute http:// or https:// URL.'
            );
        }

        $parts = parse_url($trimmed);
        if (!is_array($parts)) {
            throw new InvalidArgumentException(
                'Invalid baseUrl. Must be an absolute http:// or https:// URL.'
            );
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');

        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new InvalidArgumentException(
                'Invalid baseUrl. Must be an absolute http:// or https:// URL.'
            );
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException(
                'Invalid baseUrl. Credentials in URL are not allowed.'
            );
        }

        if (!$allowQueryAndFragment && (isset($parts['query']) || isset($parts['fragment']))) {
            throw new InvalidArgumentException(
                'Invalid baseUrl. Query strings and fragments are not allowed.'
            );
        }

        return rtrim($trimmed, '/');
    }

    /**
     * Executes an HTTP request via ext-curl with redirects disabled and strict TLS verification.
     *
     * @param array<string, string> $headers
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    public static function sendCurl(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        float $timeout
    ): array {
        self::validateBaseUrl($url, true);

        $ch = curl_init();
        if ($ch === false) {
            throw new RuntimeException('Failed to initialize cURL session');
        }

        $responseHeaders = [];
        $responseBody = '';
        $responseTooLarge = false;
        $formattedHeaders = [];
        foreach ($headers as $name => $value) {
            self::assertSafeHeader($name, $value);
            $formattedHeaders[] = trim($name) . ': ' . $value;
        }

        $timeoutMs = max(1, (int) round($timeout * 1000));
        $connectTimeoutMs = min($timeoutMs, 10_000);

        $curlOptions = [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_HTTPHEADER => $formattedHeaders,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_HEADER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_CONNECTTIMEOUT_MS => $connectTimeoutMs,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$responseBody, &$responseTooLarge): int {
                $len = strlen($chunk);
                if (strlen($responseBody) + $len > self::MAX_RESPONSE_BODY_BYTES) {
                    $responseTooLarge = true;
                    return 0; // Abort transfer cleanly via libcurl
                }
                $responseBody .= $chunk;
                return $len;
            },
            CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$responseHeaders): int {
                $len = strlen($headerLine);
                $trimmedLine = trim($headerLine);
                if ($trimmedLine === '' || str_starts_with($trimmedLine, 'HTTP/')) {
                    if (str_starts_with($trimmedLine, 'HTTP/')) {
                        $responseHeaders = [];
                    }
                    return $len;
                }
                $pos = strpos($trimmedLine, ':');
                if ($pos !== false) {
                    $key = strtolower(trim(substr($trimmedLine, 0, $pos)));
                    $val = trim(substr($trimmedLine, $pos + 1));
                    if ($key !== '') {
                        $responseHeaders[$key] = $val;
                    }
                }
                return $len;
            },
        ];

        if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
            $curlOptions[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }
        if (defined('CURLOPT_REDIR_PROTOCOLS') && defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
            $curlOptions[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }

        if ($body !== null) {
            $curlOptions[CURLOPT_POSTFIELDS] = $body;
        }

        curl_setopt_array($ch, $curlOptions);

        $ok = curl_exec($ch);
        $errno = curl_errno($ch);
        $errorMsg = curl_error($ch);
        $statusCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

        if ($responseTooLarge) {
            throw new RuntimeException('Response body exceeded 16 MiB safety limit');
        }

        if ($ok === false || $errno !== 0) {
            if ($errno === CURLE_OPERATION_TIMEDOUT) {
                throw new TimeoutTransportException(
                    sprintf('Request timed out after %ss', rtrim(rtrim(number_format($timeout, 3, '.', ''), '0'), '.'))
                );
            }
            throw new RuntimeException(
                'Network request to ngesend failed: ' . ($errorMsg !== '' ? $errorMsg : 'cURL error ' . $errno)
            );
        }

        return [$statusCode, $responseHeaders, $responseBody];
    }

    public static function assertSafeHeader(string $name, string $value): void
    {
        if (preg_match('/[\r\n\0]/', $name) === 1 || preg_match('/[\r\n\0]/', $value) === 1) {
            throw new InvalidArgumentException('Invalid HTTP header name or value.');
        }

        $trimmedName = trim($name);
        if ($trimmedName === '' || preg_match('/[: \t\r\n\0]/', $trimmedName) === 1) {
            throw new InvalidArgumentException('Invalid HTTP header name or value.');
        }
    }
}
