<?php

declare(strict_types=1);

namespace Dprmc\SageIntacctRestApi\Auth;

use Closure;
use Dprmc\SageIntacctRestApi\Contracts\TokenStore;
use Dprmc\SageIntacctRestApi\Exception\SageIntacctAuthenticationException;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class OAuthTokenProvider
{
    private readonly TokenStore $tokenStore;

    private readonly ClientInterface $httpClient;

    private readonly LoggerInterface $logger;

    /** @param (Closure(Closure): mixed)|null $synchronize Serializes token changes for a shared store. */
    public function __construct(
        private readonly SageOAuthConfig $config,
        ?TokenStore $tokenStore = null,
        ?ClientInterface $httpClient = null,
        ?LoggerInterface $logger = null,
        private readonly ?Closure $synchronize = null,
    ) {
        $this->tokenStore = $tokenStore ?? new InMemoryTokenStore();
        $this->httpClient = $httpClient ?? new Client();
        $this->logger = $logger ?? new NullLogger();
    }

    public function getAccessToken(bool $forceRefresh = false): string
    {
        $storedToken = $this->tokenStore->get();

        if (!$forceRefresh && $storedToken !== null && !$storedToken->isExpired()) {
            return $storedToken->accessToken;
        }

        if ($this->config->grantType === 'client_credentials') {
            return $this->requestConfiguredToken()->accessToken;
        }

        return $this->synchronized(function () use ($forceRefresh, $storedToken): string {
            $currentToken = $this->tokenStore->get();

            if ($currentToken !== null && !$currentToken->isExpired()
                && (!$forceRefresh || $currentToken->accessToken !== $storedToken?->accessToken)) {
                return $currentToken->accessToken;
            }

            if ($currentToken?->refreshToken !== null) {
                return $this->requestToken([
                    'grant_type' => 'refresh_token',
                    'refresh_token' => $currentToken->refreshToken,
                ], $currentToken)->accessToken;
            }

            if ($this->config->grantType === 'authorization_code') {
                throw new SageIntacctAuthenticationException('Sage authorization is required. Reconnect the Sage account.');
            }

            return $this->requestConfiguredToken()->accessToken;
        });
    }

    private function requestConfiguredToken(): OAuthToken
    {
        $tokenRequest = ['grant_type' => $this->config->grantType];

        if ($this->config->username !== null) {
            $tokenRequest['username'] = $this->config->username;
        }

        if ($this->config->scope !== null) {
            $tokenRequest['scope'] = $this->config->scope;
        }

        if ($this->config->redirectUri !== null) {
            $tokenRequest['redirect_uri'] = $this->config->redirectUri;
        }

        return $this->requestToken($tokenRequest);
    }

    public function exchangeAuthorizationCode(string $authorizationCode): OAuthToken
    {
        $tokenRequest = [
            'grant_type' => 'authorization_code',
            'code' => $authorizationCode,
        ];

        if ($this->config->redirectUri !== null) {
            $tokenRequest['redirect_uri'] = $this->config->redirectUri;
        }

        return $this->synchronized(fn (): OAuthToken => $this->requestToken($tokenRequest));
    }

    public function authorizationUrl(string $state): string
    {
        if ($this->config->redirectUri === null || $this->config->redirectUri === '') {
            throw new SageIntacctAuthenticationException(
                'A redirect URI is required to build the Sage authorization URL.',
            );
        }

        $parameters = [
            'response_type' => 'code',
            'client_id' => $this->config->clientId,
            'redirect_uri' => $this->config->redirectUri,
            'state' => $state,
        ];

        if ($this->config->scope !== null) {
            $parameters['scope'] = $this->config->scope;
        }

        return $this->config->authorizationEndpoint . '?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
    }

    public function forget(): void
    {
        $this->synchronized(fn () => $this->tokenStore->forget());
    }

    /**
     * @template T
     * @param Closure(): T $operation
     * @return T
     */
    private function synchronized(Closure $operation): mixed
    {
        return $this->synchronize === null ? $operation() : ($this->synchronize)($operation);
    }

    /**
     * @param array<string, string> $formParameters
     */
    private function requestToken(array $formParameters, ?OAuthToken $previousToken = null): OAuthToken
    {
        $formParameters += [
            'client_id' => $this->config->clientId,
            'client_secret' => $this->config->clientSecret,
        ];

        try {
            $response = $this->httpClient->request('POST', $this->config->tokenEndpoint, [
                'headers' => [
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/x-www-form-urlencoded',
                ],
                'form_params' => $formParameters,
                'http_errors' => false,
                'allow_redirects' => false,
                'connect_timeout' => 5,
                'timeout' => 15,
            ]);
        } catch (GuzzleException $exception) {
            throw new SageIntacctAuthenticationException(
                'The Sage OAuth token request failed before a response was received.',
                0,
                $exception,
            );
        }

        $payload = $this->decodeResponse($response);

        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            $this->logger->warning('Sage OAuth token request was rejected.', [
                'status' => $response->getStatusCode(),
            ]);

            if ($previousToken !== null && $this->config->grantType === 'authorization_code'
                && $response->getStatusCode() === 400 && ($payload['error'] ?? null) === 'invalid_grant') {
                $this->tokenStore->forget();
                throw new SageIntacctAuthenticationException(
                    'The Sage refresh token is no longer valid. Reconnect the Sage account.',
                    $response->getStatusCode(),
                );
            }

            throw new SageIntacctAuthenticationException(
                'Sage rejected the OAuth token request.',
                $response->getStatusCode(),
            );
        }

        if ($previousToken !== null) {
            if (($payload['refresh_token'] ?? '') === '') {
                $payload['refresh_token'] = $previousToken->refreshToken;
            }
            $payload['scope'] ??= $previousToken->scope;
        }

        try {
            $token = OAuthToken::fromResponse($payload);
        } catch (\InvalidArgumentException $exception) {
            throw new SageIntacctAuthenticationException(
                'Sage returned an invalid OAuth token response.',
                $response->getStatusCode(),
                $exception,
            );
        }

        if ($formParameters['grant_type'] === 'authorization_code'
            && in_array('offline_access', preg_split('/\s+/', trim($this->config->scope ?? '')), true)
            && ($token->refreshToken === null || $token->refreshToken === '')) {
            throw new SageIntacctAuthenticationException('Sage did not return a refresh token for offline access.');
        }

        $this->tokenStore->put($token);

        return $token;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeResponse(ResponseInterface $response): array
    {
        $contents = (string)$response->getBody();

        try {
            $payload = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new SageIntacctAuthenticationException(
                'Sage returned a non-JSON OAuth response.',
                $response->getStatusCode(),
                $exception,
            );
        }

        if (!is_array($payload)) {
            throw new SageIntacctAuthenticationException(
                'Sage returned an unexpected OAuth response shape.',
                $response->getStatusCode(),
            );
        }

        return $payload;
    }
}
