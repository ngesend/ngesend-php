<?php

declare(strict_types=1);

namespace Ngesend;

use Ngesend\Exceptions\WebhookSignatureException;

final class Webhooks
{
    public const DEFAULT_TOLERANCE_SECONDS = 300;

    /**
     * Verifies an incoming ngesend webhook request using constant-time HMAC-SHA256
     * across `{webhook-id}.{webhook-timestamp}.{rawBody}` and enforces a 5-minute
     * replay tolerance by default.
     *
     * Accepts associative header arrays (`getallheaders()`), native `$_SERVER`,
     * or Laravel/Symfony `$request->headers` (`HeaderBag`) / `$request->headers->all()`.
     *
     * @param array<string, mixed>|object $headers
     */
    public static function verifySignature(
        string $rawBody,
        array|object $headers,
        string $secret,
        int $toleranceSeconds = self::DEFAULT_TOLERANCE_SECONDS,
        ?int $nowSeconds = null
    ): bool {
        if ($toleranceSeconds < 0) {
            throw new \InvalidArgumentException('`toleranceSeconds` cannot be negative');
        }

        $trimmedSecret = trim($secret);
        if ($trimmedSecret === '') {
            return false;
        }

        $msgId = trim((string) (self::readHeader($headers, 'webhook-id') ?? ''));
        $tsRaw = trim((string) (self::readHeader($headers, 'webhook-timestamp') ?? ''));
        $sigHeader = trim((string) (self::readHeader($headers, 'webhook-signature') ?? ''));

        if ($msgId === '' || $tsRaw === '' || $sigHeader === '') {
            return false;
        }

        // Strict ASCII digits only (rejects Unicode numerals, signs, floats, and trailing newlines)
        if (preg_match('/\A[0-9]{1,18}\z/', $tsRaw) !== 1) {
            return false;
        }

        $ts = (int) $tsRaw;
        if ($ts <= 0) {
            return false;
        }

        if ($toleranceSeconds > 0) {
            $now = $nowSeconds ?? time();
            if (abs($now - $ts) > $toleranceSeconds) {
                return false;
            }
        }

        $signedContent = "{$msgId}.{$tsRaw}.{$rawBody}";
        $computed = base64_encode(hash_hmac('sha256', $signedContent, $trimmedSecret, true));

        $tokens = preg_split('/\s+/', $sigHeader) ?: [];
        $matched = false;
        foreach ($tokens as $token) {
            if (!str_starts_with($token, 'v1,')) {
                continue;
            }
            $candidate = substr($token, 3);
            if ($candidate !== '' && hash_equals($computed, $candidate)) {
                $matched = true;
            }
        }

        return $matched;
    }

    /**
     * Verifies the webhook signature and parses the raw JSON payload into an associative array.
     * Throws `WebhookSignatureException` if verification or JSON decoding fails.
     *
     * @param array<string, mixed>|object $headers
     * @return array<string, mixed>
     */
    public static function constructEvent(
        string $rawBody,
        array|object $headers,
        string $secret,
        int $toleranceSeconds = self::DEFAULT_TOLERANCE_SECONDS,
        ?int $nowSeconds = null
    ): array {
        if (!self::verifySignature($rawBody, $headers, $secret, $toleranceSeconds, $nowSeconds)) {
            throw new WebhookSignatureException('Invalid or expired ngesend webhook signature');
        }

        $decoded = json_decode($rawBody, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            throw new WebhookSignatureException('Invalid JSON body in verified ngesend webhook payload');
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed>|object $headers
     */
    private static function readHeader(array|object $headers, string $targetName): ?string
    {
        if (is_object($headers)) {
            if (method_exists($headers, 'get')) {
                $val = $headers->get($targetName);
                return is_string($val) ? $val : null;
            }
            if (method_exists($headers, 'all')) {
                $all = $headers->all();
                if (is_array($all)) {
                    $headers = $all;
                } else {
                    return null;
                }
            } else {
                return null;
            }
        }

        $lower = strtolower($targetName);
        $serverKey = 'http_' . str_replace('-', '_', $lower);

        foreach ($headers as $key => $val) {
            $kLower = strtolower((string) $key);
            if ($kLower === $lower || $kLower === $serverKey) {
                if (is_array($val)) {
                    $first = reset($val);
                    return is_string($first) ? $first : null;
                }
                return is_string($val) ? $val : null;
            }
        }

        return null;
    }
}
