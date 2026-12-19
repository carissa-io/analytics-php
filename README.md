# carissa-io/analytics (PHP)

Send [Carissa](https://carissa.io) cookie-less analytics events from your PHP server. No dependencies (cURL if you have it, PHP streams if not), PHP 8.1+.

For a web page use the JavaScript package `@carissa-io/analytics` instead: it needs no secret. This one is for your **server** and uses your analytics **credentials**.

```bash
composer require carissa-io/analytics
```

Get the credentials in the Carissa dashboard (your organization → Analytics → a property → Credentials). The secret is shown once. **Never put it in a page, an app or a repository**; keep it in the environment:

```php
use Carissa\Analytics\Client;

$analytics = new Client(getenv('CARISSA_CLIENT_ID'), getenv('CARISSA_CLIENT_SECRET'));
// or set CARISSA_ANALYTICS_CLIENT_ID / CARISSA_ANALYTICS_CLIENT_SECRET and call: new Client()

$analytics->track('signup', ['plan' => 'pro'], userId: 'u_1842');   // userId: your own id of the person (optional)
$analytics->track('invoice_paid', ['amount' => 49.0, 'currency' => 'USD']);

$analytics->trackMany([                                             // up to 100, all or nothing
    ['key' => 'export', 'user_id' => 'u_1', 'fields' => ['rows' => 120]],
    ['key' => 'login', 'method' => 'password'],
]);
```

Fields: up to 50, names `A-Za-z0-9_.-`, values string / number / boolean / null (strings up to 255 characters), nothing nested. Each event spends one event of your balance (the free monthly events go first).

## Errors

An analytics call should never break your request, so by default a failure returns `false` and `lastError()` says why (`Carissa answered 402 (analytics_no_credits).`). To get exceptions instead:

```php
$analytics = new Client($id, $secret, throw: true);   // Carissa\Analytics\AnalyticsException: ->status, ->errorCode
```

`$analytics->check()` verifies the credentials and returns the balance (`organization_id`, `events_left`, free events left) or `null`.

Options: `host` (default `https://api.carissa.io`), `timeout` in seconds (default 3), `throw`.

## Develop

```bash
composer install
composer test
```

MIT.
