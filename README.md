# ngesend/ngesend-php

Official zero-dependency PHP & Laravel SDK for the [ngesend](https://ngesend.dev) transactional email API.

- **Zero external dependencies:** requires only PHP `>=8.1`, `ext-curl`, and `ext-json`. Avoids Guzzle or PSR version conflicts across Laravel 10, 11, 12, Symfony, CodeIgniter, and WordPress.
- **Laravel-friendly:** works out of the box with Laravel Controllers, Queued Jobs, `Storage::get()` attachments, `Carbon` / `DateTimeInterface` scheduling, and `$request->headers` webhook verification.
- **Built-in idempotency & HMAC-SHA256 webhook verification:** pass `idempotencyKey` on mutating requests and verify webhook signatures in constant time via `hash_equals`.

## Installation

```bash
composer require ngesend/ngesend-php
```

## Quickstart (Native PHP)

Set `NGESEND_API_KEY` in your environment (`.env`), or pass the API key directly to `Ngesend::client(...)`:

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use Ngesend\Ngesend;
use Ngesend\Exceptions\NgesendException;

$ngesend = Ngesend::client(getenv('NGESEND_API_KEY'));

try {
    $email = $ngesend->emails->send([
        'from' => 'Acme <no-reply@acme.dev>',
        'to' => ['customer@example.com'],
        'subject' => '482910 is your Acme sign-in code',
        'html' => '<p>Your verification code is <strong>482910</strong>.</p>',
        'text' => 'Your verification code is 482910.',
    ], [
        'idempotencyKey' => 'login-otp/attempt-9f31c2',
    ]);

    echo 'Queued email ID: ' . $email['id'];
} catch (NgesendException $e) {
    error_log("{$e->statusCode} {$e->errorName}: {$e->getMessage()}");
}
```

## Using in Laravel

1. Add your API key to `.env` and `config/services.php`:

```dotenv
NGESEND_API_KEY=ngs_live_your_api_key
NGESEND_WEBHOOK_SECRET=whsec_your_signing_secret
```

```php
// config/services.php
'ngesend' => [
    'key' => env('NGESEND_API_KEY'),
    'webhook_secret' => env('NGESEND_WEBHOOK_SECRET'),
],
```

2. Bind `Ngesend` in `AppServiceProvider::register()` (optional, for dependency injection):

```php
use Ngesend\Ngesend;

$this->app->singleton(Ngesend::class, fn () => Ngesend::client(
    config('services.ngesend.key')
));
```

3. Send emails from any Controller, Queued Job, or Action (supports `Carbon` timestamps and `Storage::get()` raw binary bytes):

```php
use Illuminate\Support\Facades\Storage;
use Ngesend\Ngesend;

public function sendInvoice(Ngesend $ngesend): void
{
    $ngesend->emails->send([
        'from' => 'Acme Billing <billing@acme.dev>',
        'to' => ['customer@example.com'],
        'replyTo' => 'support@acme.dev',
        'templateId' => '3c7f8d2a-0000-4000-8000-123456789abc',
        'variables' => [
            'name' => 'Alex',
            'order_id' => '412',
        ],
        'scheduledAt' => now()->addMinutes(15),
        'attachments' => [
            [
                'filename' => 'invoice-412.pdf',
                'content' => Storage::get('invoices/invoice-412.pdf'),
                'contentType' => 'application/pdf',
            ],
        ],
    ]);
}
```

## Batch Sending (Up to 100 Emails Atomically)

```php
$batch = $ngesend->batch->send([
    [
        'from' => 'Acme <billing@acme.dev>',
        'to' => ['client1@example.com'],
        'subject' => 'Invoice #101',
        'html' => '<p>Invoice #101 is ready.</p>',
    ],
    [
        'from' => 'Acme <billing@acme.dev>',
        'to' => ['client2@example.com'],
        'subject' => 'Invoice #102',
        'html' => '<p>Invoice #102 is ready.</p>',
        'scheduledAt' => new DateTimeImmutable('+1 hour'),
    ],
], [
    'idempotencyKey' => 'batch-invoices-2026-12',
]);
```

## Verifying Webhooks (`HMAC-SHA256`)

Always pass the **raw request body** (`$request->getContent()` in Laravel or `file_get_contents('php://input')` in native PHP). Signatures older than 5 minutes (`300` seconds) are rejected by default:

### Laravel Webhook Controller

```php
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Ngesend\Exceptions\WebhookSignatureException;
use Ngesend\Webhooks;

public function handleWebhook(Request $request): JsonResponse
{
    try {
        $event = Webhooks::constructEvent(
            $request->getContent(),
            $request->headers,
            config('services.ngesend.webhook_secret')
        );
    } catch (WebhookSignatureException $e) {
        return response()->json(['error' => $e->getMessage()], 401);
    }

    if (in_array($event['type'], ['email.bounced', 'email.complained'], true)) {
        // Suppress recipient: $event['data']['to']
    }

    return response()->json(['received' => true]);
}
```

### Native PHP Webhook Endpoint

```php
$rawBody = (string) file_get_contents('php://input');

try {
    $event = \Ngesend\Webhooks::constructEvent(
        $rawBody,
        $_SERVER, // or getallheaders()
        (string) getenv('NGESEND_WEBHOOK_SECRET')
    );
    http_response_code(200);
    echo json_encode(['received' => true]);
} catch (\Ngesend\Exceptions\WebhookSignatureException $e) {
    http_response_code(401);
    echo json_encode(['error' => $e->getMessage()]);
}
```

## Resource Management (`FULL_ACCESS` API Key)

```php
// Scheduled emails
$ngesend->emails->get('email-uuid');
$ngesend->emails->list();
$ngesend->emails->update('email-uuid', ['scheduledAt' => '2026-12-28T09:00:00Z']);
$ngesend->emails->cancel('email-uuid');

// Domains
$domain = $ngesend->domains->create(['domainName' => 'mail.acme.dev']);
$ngesend->domains->verify($domain['id']);
$ngesend->domains->list();

// API keys, templates, and webhooks
$ngesend->apiKeys->list();
$ngesend->templates->list();
$ngesend->webhooks->list();
```

## Tuple Response Mode (`throwOnError: false`)

By default, non-2xx responses throw `NgesendException` (`$e->statusCode`, `$e->errorName`, `$e->retryAfter`). If you prefer `{data, error}` arrays without exceptions:

```php
$ngesend = Ngesend::client(getenv('NGESEND_API_KEY'), [
    'throwOnError' => false,
]);

$res = $ngesend->emails->send([...]);
if ($res['error'] !== null) {
    echo $res['error']['status_code'] . ': ' . $res['error']['message'];
} else {
    echo $res['data']['id'];
}
```

## Documentation & Pricing

- API Reference: [https://ngesend.dev/docs](https://ngesend.dev/docs)
- Pay-as-You-Send Quota Packs: [https://ngesend.dev/price](https://ngesend.dev/price)
- Console: [https://ngesend.dev/console](https://ngesend.dev/console)

## License

MIT
