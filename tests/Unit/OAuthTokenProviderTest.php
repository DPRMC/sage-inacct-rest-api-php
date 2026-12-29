<?php

declare(strict_types=1);

namespace Tests\Unit;

use DateTimeImmutable;
use Dprmc\SageIntacctRestApi\Auth\InMemoryTokenStore;
use Dprmc\SageIntacctRestApi\Auth\OAuthToken;
use Dprmc\SageIntacctRestApi\Auth\OAuthTokenProvider;
use Dprmc\SageIntacctRestApi\Auth\SageOAuthConfig;
use Dprmc\SageIntacctRestApi\Exception\SageIntacctAuthenticationException;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class OAuthTokenProviderTest extends TestCase
{
    public function test_it_requests_and_reuses_a_client_credentials_token(): void
    {
        $handler = HandlerStack::create(new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'access_token' => 'access-token',
                'expires_in' => 3600,
                'token_type' => 'Bearer',
            ], JSON_THROW_ON_ERROR)),
        ]));

        $provider = new OAuthTokenProvider(
            new SageOAuthConfig('client-id', 'client-secret', 'user@company|Top level'),
            new InMemoryTokenStore(),
            new Client(['handler' => $handler]),
        );

        self::assertSame('access-token', $provider->getAccessToken());
        self::assertSame('access-token', $provider->getAccessToken());
    }

    public function test_it_refreshes_an_expired_authorization_code_token(): void
    {
        $handler = HandlerStack::create(new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'access_token' => 'refreshed-token',
                'refresh_token' => 'rotated-refresh-token',
                'expires_in' => 3600,
            ], JSON_THROW_ON_ERROR)),
        ]));

        $history = [];
        $handler->push(Middleware::history($history));

        $store = new InMemoryTokenStore();
        $store->put(new OAuthToken(
            accessToken: 'expired-token',
            refreshToken: 'refresh-token',
            expiresAt: new DateTimeImmutable('-1 minute'),
        ));

        $provider = new OAuthTokenProvider(
            new SageOAuthConfig('client-id', 'client-secret', grantType: 'authorization_code'),
            $store,
            new Client(['handler' => $handler]),
        );

        self::assertSame('refreshed-token', $provider->getAccessToken());
        self::assertSame('rotated-refresh-token', $store->get()?->refreshToken);
        parse_str((string)$history[0]['request']->getBody(), $form);
        self::assertSame([
            'grant_type' => 'refresh_token',
            'refresh_token' => 'refresh-token',
            'client_id' => 'client-id',
            'client_secret' => 'client-secret',
        ], $form);
    }

    public function test_it_retains_a_refresh_token_when_the_response_omits_a_replacement(): void
    {
        $store = new InMemoryTokenStore();
        $store->put(new OAuthToken('expired-token', 'existing-refresh', new DateTimeImmutable('-1 minute'), 'offline_access'));
        $handler = HandlerStack::create(new MockHandler([
            new Response(200, [], '{"access_token":"fresh","expires_in":3600}'),
        ]));
        $provider = new OAuthTokenProvider(
            new SageOAuthConfig('client-id', 'client-secret', grantType: 'authorization_code'),
            $store,
            new Client(['handler' => $handler]),
        );

        self::assertSame('fresh', $provider->getAccessToken());
        self::assertSame('existing-refresh', $store->get()?->refreshToken);
        self::assertSame('offline_access', $store->get()?->scope);
    }

    public function test_it_preserves_the_connection_on_a_temporary_error_and_requires_reconnect_after_revocation(): void
    {
        $store = new InMemoryTokenStore();
        $store->put(new OAuthToken('expired-token', 'existing-refresh', new DateTimeImmutable('-1 minute')));
        $handler = HandlerStack::create(new MockHandler([
            new Response(503, [], '{"error":"temporarily_unavailable"}'),
            new Response(400, [], '{"error":"invalid_grant"}'),
        ]));
        $provider = new OAuthTokenProvider(
            new SageOAuthConfig('client-id', 'client-secret', grantType: 'authorization_code'),
            $store,
            new Client(['handler' => $handler]),
        );

        try {
            $provider->getAccessToken();
            self::fail('Expected a temporary Sage rejection.');
        } catch (SageIntacctAuthenticationException $exception) {
            self::assertSame(503, $exception->getCode());
        }
        self::assertSame('existing-refresh', $store->get()?->refreshToken);

        try {
            $provider->getAccessToken();
            self::fail('Expected the rejected refresh token to require reconnection.');
        } catch (SageIntacctAuthenticationException $exception) {
            self::assertStringContainsString('Reconnect the Sage account', $exception->getMessage());
        }
        self::assertNull($store->get());

        $this->expectExceptionMessage('Sage authorization is required');
        $provider->getAccessToken();
    }

    public function test_it_reuses_the_token_another_request_refreshed_while_waiting_to_refresh(): void
    {
        $store = new InMemoryTokenStore();
        $store->put(new OAuthToken('previous-token', 'old-refresh', new DateTimeImmutable('+1 hour')));
        $handler = HandlerStack::create(new MockHandler());
        $provider = new OAuthTokenProvider(
            new SageOAuthConfig('client-id', 'client-secret', grantType: 'authorization_code'),
            $store,
            new Client(['handler' => $handler]),
            synchronize: static function (\Closure $operation) use ($store): string {
                $store->put(new OAuthToken('new-token', 'rotated-refresh', new DateTimeImmutable('+1 hour')));

                return $operation();
            },
        );

        self::assertSame('new-token', $provider->getAccessToken(true));
        self::assertSame('rotated-refresh', $store->get()?->refreshToken);
    }
}
