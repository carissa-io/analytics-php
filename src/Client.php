<?php

declare(strict_types=1);

namespace Carissa\Analytics;

/**
 * Sends events to Carissa from your server with your analytics credentials (dashboard → Analytics → Credentials).
 * The secret must never reach a browser or a repository: read it from the environment.
 *
 *   $analytics = new \Carissa\Analytics\Client(getenv('CARISSA_CLIENT_ID'), getenv('CARISSA_CLIENT_SECRET'));
 *   $analytics->track('signup', ['plan' => 'pro'], userId: 'u_1842');
 *
 * By default a failure never breaks your request: the call returns false and `lastError()` says why. Create the client
 * with `throw: true` to get an AnalyticsException instead.
 */
final class Client
{
    public const DEFAULT_HOST = 'https://api.carissa.io';
    public const BATCH_MAX = 100;

    /** @var callable(string, array<string,string>, string, float): array{0:int,1:string} */
    private $transport;
    private ?string $lastError = null;
    private string $clientId;
    private string $clientSecret;

    /**
     * @param string|null   $clientId     Default: env CARISSA_ANALYTICS_CLIENT_ID
     * @param string|null   $clientSecret Default: env CARISSA_ANALYTICS_CLIENT_SECRET
     * @param string        $host         Carissa's API
     * @param float         $timeout      Seconds to wait for the API
     * @param bool          $throw        Throw AnalyticsException instead of returning false
     * @param callable|null $transport    fn(string $url, array $headers, string $body, float $timeout): array{status, body}; for tests
     */
    public function __construct(
        ?string $clientId = null,
        ?string $clientSecret = null,
        private string $host = self::DEFAULT_HOST,
        private float $timeout = 3.0,
        private bool $throw = false,
        ?callable $transport = null,
    ) {
        $this->clientId = $clientId ?? ((string) (getenv('CARISSA_ANALYTICS_CLIENT_ID') ?: ''));
        $this->clientSecret = $clientSecret ?? ((string) (getenv('CARISSA_ANALYTICS_CLIENT_SECRET') ?: ''));
        $this->host = rtrim($host, '/');
        $this->transport = $transport ?? [self::class, 'send'];
    }

    /**
     * One event. `$fields`: up to 50 scalar values (string, int, float, bool, null), names `A-Za-z0-9_.-`, strings up to 255 characters.
     * `$userId` is your own id of the person (leave it out for an event without a session).
     */
    public function track(string $key, array $fields = [], ?string $userId = null): bool
    {
        return $this->post('/api/v1/public/analytics/events', $this->event($key, $fields, $userId));
    }

    /**
     * Up to 100 events at once, all or nothing. Each item: ['key' => 'signup', 'user_id' => 'u1', 'fields' => [...]]
     * or the flat form ['key' => 'signup', 'plan' => 'pro'].
     */
    public function trackMany(array $events): bool
    {
        if ($events === []) {
            return true;
        }
        if (count($events) > self::BATCH_MAX) {
            return $this->fail('At most ' . self::BATCH_MAX . ' events per call.', 0, 'analytics_too_many_events');
        }
        $body = [];
        foreach ($events as $event) {
            $key = (string) ($event['key'] ?? '');
            $userId = isset($event['user_id']) ? (string) $event['user_id'] : null;
            $fields = isset($event['fields']) && is_array($event['fields'])
                ? $event['fields']
                : array_diff_key($event, ['key' => 1, 'user_id' => 1, 'fields' => 1]);
            $body[] = $this->event($key, $fields, $userId);
        }
        return $this->post('/api/v1/public/analytics/events/batch', ['events' => $body]);
    }

    /** Checks the credentials and reads the balance: ['organization_id' => 1, 'events_left' => ..., ...]; null on failure. */
    public function check(): ?array
    {
        [$status, $body] = $this->request('GET', '/api/v1/public/analytics', null);
        return $this->accepted($status, $body) ? ($this->decode($body)['response'] ?? []) : null;
    }

    /** Why the last call returned false / null (null after a success). */
    public function lastError(): ?string
    {
        return $this->lastError;
    }

    /** @return array<string,mixed> */
    private function event(string $key, array $fields, ?string $userId): array
    {
        // The event's own handle and user always win over same-named fields.
        $event = array_diff_key($fields, ['key' => 1, 'user_id' => 1]);
        $event['key'] = $key;
        if ($userId !== null && $userId !== '') {
            $event['user_id'] = $userId;
        }
        return $event;
    }

    private function post(string $path, array $payload): bool
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            return $this->fail('The event could not be encoded as JSON.', 0, 'analytics_encode');
        }
        [$status, $body] = $this->request('POST', $path, $json);
        return $this->accepted($status, $body);
    }

    /** @return array{0:int,1:string} */
    private function request(string $method, string $path, ?string $json): array
    {
        if ($this->clientId === '' || $this->clientSecret === '') {
            $this->fail('Missing analytics credentials (client id and secret).', 0, 'analytics_credentials');
            return [0, ''];
        }
        $headers = [
            'X-Client-Id' => $this->clientId,
            'X-Client-Secret' => $this->clientSecret,
            'Accept' => 'application/json',
            'User-Agent' => 'carissa-analytics-php/1',
        ];
        if ($method === 'POST') {
            $headers['Content-Type'] = 'application/json';
        }
        try {
            return ($this->transport)($method . ' ' . $this->host . $path, $headers, $json ?? '', $this->timeout);
        } catch (\Throwable $e) {
            $this->fail('Carissa could not be reached: ' . $e->getMessage(), 0, null, $e);
            return [0, ''];
        }
    }

    private function accepted(int $status, string $body): bool
    {
        if ($status >= 200 && $status < 300) {
            $this->lastError = null;
            return true;
        }
        if ($status === 0 && $this->lastError !== null) {
            return false; // request() already failed
        }
        $decoded = $this->decode($body);
        $code = $decoded['errors']['error'] ?? $decoded['response']['error'] ?? null;
        return $this->fail("Carissa answered {$status}" . ($code ? " ({$code})" : '') . '.', $status, is_string($code) ? $code : null);
    }

    /** @return array<string,mixed> */
    private function decode(string $body): array
    {
        $decoded = json_decode($body, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function fail(string $message, int $status, ?string $code, ?\Throwable $previous = null): bool
    {
        $this->lastError = $message;
        if ($this->throw) {
            throw new AnalyticsException($message, $status, $code, $previous);
        }
        return false;
    }

    /**
     * The default transport: cURL when available, else PHP streams. First argument is "METHOD url".
     *
     * @param array<string,string> $headers
     * @return array{0:int,1:string}
     */
    public static function send(string $target, array $headers, string $body, float $timeout): array
    {
        [$method, $url] = explode(' ', $target, 2);
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }
        if (function_exists('curl_init')) {
            $curl = curl_init($url);
            curl_setopt_array($curl, [
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $lines,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT_MS => (int) ($timeout * 1000),
                CURLOPT_CONNECTTIMEOUT_MS => (int) (min($timeout, 3.0) * 1000),
                CURLOPT_FOLLOWLOCATION => false,
            ]);
            if ($method === 'POST') {
                curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
            }
            $answer = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $error = curl_error($curl);
            curl_close($curl);
            if ($answer === false) {
                throw new \RuntimeException($error !== '' ? $error : 'request failed');
            }
            return [$status, (string) $answer];
        }
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", $lines),
            'content' => $body,
            'timeout' => $timeout,
            'ignore_errors' => true,
        ]]);
        $answer = @file_get_contents($url, false, $context);
        if ($answer === false) {
            throw new \RuntimeException('request failed');
        }
        $status = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $status = (int) $m[1];
            }
        }
        return [$status, $answer];
    }
}
