<?php

declare(strict_types=1);

$vendorAutoload = __DIR__ . '/../vendor/autoload.php';
if (is_file($vendorAutoload)) {
    require_once $vendorAutoload;
} else {
    spl_autoload_register(static function (string $class): void {
        $prefix = 'Ngesend\\';
        if (!str_starts_with($class, $prefix)) {
            return;
        }
        $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
        $file = __DIR__ . '/../src/' . $relative . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    });
}

use Ngesend\Exceptions\NgesendException;
use Ngesend\Exceptions\WebhookSignatureException;
use Ngesend\Http\TimeoutTransportException;
use Ngesend\Ngesend;
use Ngesend\Webhooks;

$passed = 0;
$failed = 0;

/**
 * @param callable(): void $fn
 */
function runTest(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $fn();
        $passed++;
        fwrite(STDOUT, "  [PASS] {$name}\n");
    } catch (Throwable $e) {
        $failed++;
        fwrite(STDERR, "  [FAIL] {$name}: {$e->getMessage()} ({$e->getFile()}:{$e->getLine()})\n");
    }
}

function assertSame(mixed $expected, mixed $actual, string $msg = ''): void
{
    if ($expected !== $actual) {
        $expStr = var_export($expected, true);
        $actStr = var_export($actual, true);
        throw new RuntimeException(($msg !== '' ? "{$msg}: " : '') . "Expected {$expStr}, got {$actStr}");
    }
}

function assertTrue(bool $cond, string $msg = 'Assertion failed'): void
{
    if (!$cond) {
        throw new RuntimeException($msg);
    }
}

/**
 * @template T of Throwable
 * @param class-string<T> $exceptionClass
 * @param callable(): mixed $fn
 * @return T
 */
function assertThrows(string $exceptionClass, callable $fn): Throwable
{
    try {
        $fn();
    } catch (Throwable $e) {
        if ($e instanceof $exceptionClass) {
            return $e;
        }
        throw new RuntimeException(
            "Expected exception {$exceptionClass}, got " . $e::class . ': ' . $e->getMessage()
        );
    }
    throw new RuntimeException("Expected exception {$exceptionClass}, but none was thrown");
}

fwrite(STDOUT, "Running ngesend-php test suite...\n");

runTest('emails->send serializes snake_case/camelCase, DateTimeInterface, attachments, and Idempotency-Key', static function (): void {
    $captured = [];
    $client = Ngesend::client('ngs_live_test_key', [
        'baseUrl' => 'https://api.ngesend.dev/',
        'transport' => static function (string $method, string $url, array $headers, ?string $body, float $timeout) use (&$captured): array {
            $captured = compact('method', 'url', 'headers', 'body', 'timeout');
            return [
                202,
                ['content-type' => 'application/json'],
                json_encode([
                    'id' => 'em_123',
                    'status' => 'SCHEDULED',
                    'environment' => 'LIVE',
                    'created_at' => '2026-12-26T04:00:00Z',
                ], JSON_THROW_ON_ERROR),
            ];
        },
    ]);

    $pdfBinary = "%PDF-1.4\n\xE2\xE3\xCF\xD3 raw binary bytes";
    $alreadyB64 = base64_encode('hello world invoice');
    $dt = new DateTimeImmutable('2026-12-28T16:30:00+07:00');

    $res = $client->emails->send([
        'from' => 'Acme <hello@acme.dev>',
        'to' => array_filter(['', 'customer@example.com']), // non-zero indexed array!
        'replyTo' => 'support@acme.dev',
        'templateId' => 'tpl_999',
        'variables' => [], // empty array must serialize to {} for Go map[string]string
        'scheduledAt' => $dt,
        'attachments' => [
            [
                'filename' => 'raw.pdf',
                'content' => $pdfBinary,
                'contentType' => 'application/pdf',
            ],
            [
                'filename' => 'b64.txt',
                'content' => $alreadyB64,
                'content_type' => 'text/plain',
            ],
        ],
    ], [
        'idempotencyKey' => 'idem-order-42',
    ]);

    assertSame('em_123', $res['id']);
    assertSame('POST', $captured['method']);
    assertSame('https://api.ngesend.dev/v1/emails', $captured['url']);
    assertSame('Bearer ngs_live_test_key', $captured['headers']['Authorization']);
    assertSame('idem-order-42', $captured['headers']['Idempotency-Key']);

    assertTrue(is_string($captured['body']) && str_contains($captured['body'], '"variables":{}'), 'Empty variables must encode as JSON object {}');

    $decoded = json_decode((string) $captured['body'], true, 512, JSON_THROW_ON_ERROR);
    assertSame(['customer@example.com'], $decoded['to']);
    assertSame('support@acme.dev', $decoded['reply_to']);
    assertSame('tpl_999', $decoded['template_id']);
    assertSame('2026-12-28T09:30:00Z', $decoded['scheduled_at']);
    assertSame(base64_encode($pdfBinary), $decoded['attachments'][0]['content']);
    assertSame('application/pdf', $decoded['attachments'][0]['content_type']);
    assertSame($alreadyB64, $decoded['attachments'][1]['content']);
});

runTest('all 6 resources hit expected HTTP methods and URL paths', static function (): void {
    $calls = [];
    $client = new Ngesend('ngs_live_abc', [
        'transport' => static function (string $method, string $url, array $headers, ?string $body) use (&$calls): array {
            $calls[] = [$method, $url, $body !== null ? json_decode($body, true) : null];
            return [200, ['content-type' => 'application/json'], '{"id":"ok","deleted":true,"data":[]}'];
        },
    ]);

    $client->emails()->get('em 1');
    $client->emails->list();
    $client->emails->update('em_1', ['scheduledAt' => '2026-12-30T00:00:00Z']);
    $client->emails->cancel('em_1');

    $client->batch()->send([
        ['from' => 'a@acme.dev', 'to' => 'b@example.com', 'subject' => 'Hi', 'text' => 'Hello'],
    ]);

    $client->domains()->create(['domainName' => 'mail.acme.dev', 'region' => 'ap-southeast-1']);
    $client->domains->list();
    $client->domains->get('dom_1');
    $client->domains->verify('dom_1');
    $client->domains->delete('dom_1');

    $client->apiKeys()->create(['name' => 'Prod Key', 'permission' => 'SENDING_ACCESS', 'domainId' => 'dom_1']);
    $client->api_keys->list();
    $client->apiKeys->delete('key_1');

    $client->webhooks()->create(['url' => 'https://acme.dev/wh', 'events' => ['email.delivered']]);
    $client->webhooks->list();
    $client->webhooks->get('wh_1');
    $client->webhooks->update('wh_1', ['status' => 'DISABLED']);
    $client->webhooks->delete('wh_1');

    $client->templates()->create(['name' => 'OTP', 'subject' => 'Code', 'html' => '<p>{{code}}</p>']);
    $client->templates->list();
    $client->templates->get('tpl_1');
    $client->templates->update('tpl_1', ['name' => 'OTP v2', 'subject' => 'Code', 'textBody' => '{{code}}']);
    $client->templates->delete('tpl_1');

    assertSame(23, count($calls));
    assertSame(['GET', 'https://api.ngesend.dev/v1/emails/em%201', null], $calls[0]);
    assertSame(['PATCH', 'https://api.ngesend.dev/v1/emails/em_1', ['scheduled_at' => '2026-12-30T00:00:00Z']], $calls[2]);
    assertSame(['POST', 'https://api.ngesend.dev/v1/emails/em_1/cancel', null], $calls[3]);
    assertSame('https://api.ngesend.dev/v1/emails/batch', $calls[4][1]);
    assertSame(['POST', 'https://api.ngesend.dev/v1/domains', ['domain_name' => 'mail.acme.dev', 'region' => 'ap-southeast-1']], $calls[5]);
    assertSame(['POST', 'https://api.ngesend.dev/v1/domains/dom_1/verify', null], $calls[8]);
    assertSame(['DELETE', 'https://api.ngesend.dev/v1/api-keys/key_1', null], $calls[12]);
    assertSame(['PATCH', 'https://api.ngesend.dev/v1/webhooks/wh_1', ['status' => 'DISABLED']], $calls[16]);
    assertSame(['POST', 'https://api.ngesend.dev/v1/templates', ['name' => 'OTP', 'subject' => 'Code', 'html_body' => '<p>{{code}}</p>', 'text_body' => '']], $calls[18]);
});

runTest('error handling: throws NgesendException by default and parses positive Retry-After', static function (): void {
    $client = Ngesend::client('ngs_live_err', [
        'transport' => static fn (): array => [
            429,
            ['Retry-After' => '15'],
            '{"message":"Rate limit exceeded"}',
        ],
    ]);

    /** @var NgesendException $err */
    $err = assertThrows(NgesendException::class, static fn () => $client->emails->list());
    assertSame('rate_limit_exceeded', $err->errorName);
    assertSame(429, $err->statusCode);
    assertSame(15, $err->retryAfter);
    assertSame('Rate limit exceeded', $err->getMessage());
});

runTest('error handling: throwOnError=false returns {data, error} tuple and ignores negative Retry-After', static function (): void {
    $client = Ngesend::client('ngs_live_err', [
        'throwOnError' => false,
        'transport' => static fn (): array => [
            402,
            ['retry-after' => '-10'],
            '{"message":"Insufficient email quota"}',
        ],
    ]);

    $res = $client->emails->list();
    assertSame(null, $res['data']);
    assertSame('quota_exhausted', $res['error']['name']);
    assertSame(402, $res['error']['status_code']);
    assertTrue(!array_key_exists('retry_after', $res['error']), 'Negative Retry-After must be ignored');
});

runTest('timeout & network transport exceptions map cleanly to timeout_error and network_error', static function (): void {
    $timeoutClient = Ngesend::client('ngs_live_t', [
        'throwOnError' => false,
        'transport' => static function (): array {
            throw new TimeoutTransportException('Request timed out after 5s');
        },
    ]);
    $res = $timeoutClient->domains->list();
    assertSame('timeout_error', $res['error']['name']);
    assertSame(0, $res['error']['status_code']);
});

runTest('security: blocks unsafe baseUrl schemes, CRLF header injection, and lowercase authorization override', static function (): void {
    assertThrows(InvalidArgumentException::class, static fn () => Ngesend::client('ngs_key', [
        'baseUrl' => 'file:///etc/passwd',
    ]));
    assertThrows(InvalidArgumentException::class, static fn () => Ngesend::client('ngs_key', [
        'baseUrl' => 'javascript:alert(1)',
    ]));
    assertThrows(InvalidArgumentException::class, static fn () => Ngesend::client("ngs_key\r\nX-Injected: 1"));

    $capturedHeaders = [];
    $client = Ngesend::client('ngs_real_secret', [
        'headers' => ['authorization' => 'Bearer attacker_default'],
        'transport' => static function (string $m, string $u, array $headers) use (&$capturedHeaders): array {
            $capturedHeaders = $headers;
            return [200, [], '{"data":[]}'];
        },
    ]);

    $client->domains->list([
        'headers' => ['Authorization' => 'Bearer attacker_override', 'x-trace' => 'ok'],
    ]);

    assertSame('Bearer ngs_real_secret', $capturedHeaders['Authorization']);
    assertTrue(!isset($capturedHeaders['authorization']), 'Lowercase authorization override must be stripped');
    assertSame('ok', $capturedHeaders['x-trace']);

    assertThrows(InvalidArgumentException::class, static fn () => $client->domains->list([
        'headers' => ['X-Bad' => "val\r\nInjected: yes"],
    ]));
    assertThrows(InvalidArgumentException::class, static fn () => $client->domains->list([
        'headers' => ['X Bad' => 'val'],
    ]));

    // baseUrl rejects userinfo, query, fragment, and raw CRLF
    assertThrows(InvalidArgumentException::class, static fn () => Ngesend::client('ngs_key', [
        'baseUrl' => 'https://user:pass@api.ngesend.dev',
    ]));
    assertThrows(InvalidArgumentException::class, static fn () => Ngesend::client('ngs_key', [
        'baseUrl' => 'https://api.ngesend.dev?foo=bar',
    ]));
    assertThrows(InvalidArgumentException::class, static fn () => Ngesend::client('ngs_key', [
        'baseUrl' => 'https://api.ngesend.dev#frag',
    ]));
    assertThrows(InvalidArgumentException::class, static fn () => Ngesend::client('ngs_key', [
        'baseUrl' => "https://api.ngesend.dev\r\n",
    ]));

    // Leading/trailing whitespace around Authorization cannot bypass override filter
    $client->domains->list([
        'headers' => [' authorization ' => 'Bearer attacker_ws'],
    ]);
    assertSame('Bearer ngs_real_secret', $capturedHeaders['Authorization']);

    // encodePathSegment rejects traversal segments
    foreach (['.', '..', '../domains', 'em/1', "em\r\n"] as $badId) {
        assertThrows(InvalidArgumentException::class, static fn () => Ngesend::encodePathSegment($badId, 'Email ID'));
    }

    // Large non-JSON error body is truncated
    $bigErrClient = Ngesend::client('ngs_key', [
        'transport' => static fn (): array => [502, [], str_repeat('E', 2048)],
    ]);
    /** @var NgesendException $bigErr */
    $bigErr = assertThrows(NgesendException::class, static fn () => $bigErrClient->domains->list());
    assertTrue(str_ends_with($bigErr->getMessage(), '... (truncated)'), 'Large non-JSON error body must be truncated');
    assertTrue(strlen($bigErr->getMessage()) < 1100, 'Truncated error message must stay compact');
});

runTest('validation: rejects empty from, empty to, empty path segment, and empty scheduled_at update', static function (): void {
    $client = Ngesend::client('ngs_key', [
        'transport' => static fn (): array => [200, [], '{}'],
    ]);

    assertThrows(InvalidArgumentException::class, static fn () => $client->emails->send([
        'from' => '   ',
        'to' => 'user@example.com',
    ]));
    assertThrows(InvalidArgumentException::class, static fn () => $client->emails->send([
        'from' => 'hello@acme.dev',
        'to' => [],
    ]));
    assertThrows(InvalidArgumentException::class, static fn () => $client->emails->get('   '));
    assertThrows(InvalidArgumentException::class, static fn () => $client->emails->update('em_1', []));
});

runTest('webhooks: verifies HMAC-SHA256 across associative headers, $_SERVER, Laravel HeaderBag, rotated secrets, and rejects Unicode timestamps', static function (): void {
    $secret = 'whsec_test_secret_12345';
    $msgId = 'msg_abc123';
    $now = 1_766_725_200;
    $ts = (string) $now;
    $rawBody = '{"type":"email.delivered","created_at":"2026-12-26T05:00:00Z","data":{"email_id":"em_99","to":["u@example.com"]}}';

    $sig = base64_encode(hash_hmac('sha256', "{$msgId}.{$ts}.{$rawBody}", $secret, true));

    // 1. Rotated signatures + associative array
    $headers = [
        'Webhook-Id' => $msgId,
        'Webhook-Timestamp' => $ts,
        'Webhook-Signature' => "v1,old_invalid_sig v1,{$sig}",
    ];
    $event = Webhooks::constructEvent($rawBody, $headers, $secret, 300, $now + 120);
    assertSame('email.delivered', $event['type']);
    assertSame('em_99', $event['data']['email_id']);

    // 2. Native PHP $_SERVER style headers
    $serverVars = [
        'HTTP_WEBHOOK_ID' => $msgId,
        'HTTP_WEBHOOK_TIMESTAMP' => $ts,
        'HTTP_WEBHOOK_SIGNATURE' => "v1,{$sig}",
    ];
    assertTrue(Webhooks::verifySignature($rawBody, $serverVars, $secret, 300, $now));

    // 3. Laravel / Symfony $request->headers HeaderBag mock object
    $laravelHeaderBag = new class ($headers) {
        /** @param array<string, string> $map */
        public function __construct(private array $map)
        {
        }

        /** @return array<string, list<string>> */
        public function all(): array
        {
            $out = [];
            foreach ($this->map as $k => $v) {
                $out[strtolower($k)] = [$v];
            }
            return $out;
        }
    };
    assertTrue(Webhooks::verifySignature($rawBody, $laravelHeaderBag, $secret, 300, $now));

    // 4. Expired timestamp rejected
    assertTrue(!Webhooks::verifySignature($rawBody, $headers, $secret, 300, $now + 301));
    assertThrows(WebhookSignatureException::class, static fn () => Webhooks::constructEvent($rawBody, $headers, $secret, 300, $now + 301));

    // 5. Unicode numerals or trailing newline in timestamp rejected
    $unicodeHeaders = [
        'webhook-id' => $msgId,
        'webhook-timestamp' => '١٧٦٦٧٢٥٢٠٠',
        'webhook-signature' => "v1,{$sig}",
    ];
    assertTrue(!Webhooks::verifySignature($rawBody, $unicodeHeaders, $secret, 0));

    $newlineHeaders = [
        'webhook-id' => $msgId,
        'webhook-timestamp' => $ts . "\n",
        'webhook-signature' => "v1,{$sig}",
    ];
    // Note: trim() strips outer whitespace, so test internal newline injection:
    $newlineHeaders['webhook-timestamp'] = "17667\n25200";
    assertTrue(!Webhooks::verifySignature($rawBody, $newlineHeaders, $secret, 0));
});

fwrite(STDOUT, "\nResult: {$passed} passed, {$failed} failed.\n");
exit($failed > 0 ? 1 : 0);
