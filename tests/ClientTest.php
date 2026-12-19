<?php

declare(strict_types=1);

namespace Carissa\Analytics\Tests;

use Carissa\Analytics\AnalyticsException;
use Carissa\Analytics\Client;
use PHPUnit\Framework\TestCase;

final class ClientTest extends TestCase
{
    /** @var list<array{target:string,headers:array,body:string}> */
    private array $calls = [];

    private function client(int $status = 200, string $body = '{"status":200,"response":{"accepted":1}}', bool $throw = false): Client
    {
        $this->calls = [];
        return new Client('ack_id', 'acs_secret', 'https://api.test/', 3.0, $throw, function (string $target, array $headers, string $payload) use ($status, $body): array {
            $this->calls[] = ['target' => $target, 'headers' => $headers, 'body' => $payload];
            return [$status, $body];
        });
    }

    public function testTrackSendsTheEventWithTheCredentialsAsHeaders(): void
    {
        $ok = $this->client()->track('signup', ['plan' => 'pro', 'key' => 'ignored', 'n' => 3], 'u_1');
        $this->assertTrue($ok);
        $this->assertSame('POST https://api.test/api/v1/public/analytics/events', $this->calls[0]['target']);
        $this->assertSame('ack_id', $this->calls[0]['headers']['X-Client-Id']);
        $this->assertSame('acs_secret', $this->calls[0]['headers']['X-Client-Secret']);
        $this->assertSame(['plan' => 'pro', 'n' => 3, 'key' => 'signup', 'user_id' => 'u_1'], json_decode($this->calls[0]['body'], true));
    }

    public function testNoUserIdMeansAnEventWithoutASession(): void
    {
        $this->client()->track('cron_ran');
        $this->assertSame(['key' => 'cron_ran'], json_decode($this->calls[0]['body'], true));
    }

    public function testTrackManyAcceptsBothShapes(): void
    {
        $client = $this->client();
        $this->assertTrue($client->trackMany([['key' => 'a', 'fields' => ['x' => 1], 'user_id' => 'u'], ['key' => 'b', 'y' => 2]]));
        $this->assertSame('POST https://api.test/api/v1/public/analytics/events/batch', $this->calls[0]['target']);
        $this->assertSame(['events' => [['x' => 1, 'key' => 'a', 'user_id' => 'u'], ['y' => 2, 'key' => 'b']]], json_decode($this->calls[0]['body'], true));
        $this->assertTrue($client->trackMany([]));
        $this->assertCount(1, $this->calls);
        $this->assertFalse($client->trackMany(array_fill(0, 101, ['key' => 'x'])));
        $this->assertStringContainsString('At most 100', (string) $client->lastError());
    }

    public function testAFailureReturnsFalseAndSaysWhy(): void
    {
        $client = $this->client(402, '{"status":402,"errors":{"error":"analytics_no_credits"}}');
        $this->assertFalse($client->track('e'));
        $this->assertStringContainsString('402', (string) $client->lastError());
        $this->assertStringContainsString('analytics_no_credits', (string) $client->lastError());
    }

    public function testThrowModeThrowsWithTheStatusAndCode(): void
    {
        $client = $this->client(402, '{"errors":{"error":"analytics_no_credits"}}', true);
        try {
            $client->track('e');
            $this->fail('expected an exception');
        } catch (AnalyticsException $e) {
            $this->assertSame(402, $e->status);
            $this->assertSame('analytics_no_credits', $e->errorCode);
        }
    }

    public function testMissingCredentialsNeverCallTheApi(): void
    {
        putenv('CARISSA_ANALYTICS_CLIENT_ID');
        putenv('CARISSA_ANALYTICS_CLIENT_SECRET');
        $called = false;
        $client = new Client(null, null, transport: function () use (&$called): array { $called = true; return [200, '{}']; });
        $this->assertFalse($client->track('e'));
        $this->assertFalse($called);
        $this->assertStringContainsString('credentials', (string) $client->lastError());
    }

    public function testAnUnreachableApiDoesNotBreakTheCaller(): void
    {
        $client = new Client('i', 's', transport: function (): array { throw new \RuntimeException('timeout'); });
        $this->assertFalse($client->track('e'));
        $this->assertStringContainsString('timeout', (string) $client->lastError());
    }

    public function testCheckReadsTheBalance(): void
    {
        $client = $this->client(200, '{"status":200,"response":{"organization_id":1,"events_left":5}}');
        $this->assertSame(['organization_id' => 1, 'events_left' => 5], $client->check());
        $this->assertSame('GET https://api.test/api/v1/public/analytics', $this->calls[0]['target']);
        $this->assertNull($this->client(401, '{}')->check());
    }
}
