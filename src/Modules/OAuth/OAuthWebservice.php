<?php

declare(strict_types=1);

namespace bapersbw\Modules\OAuth;

use bapersbw\Attributes\AllowAnonymous;
use bapersbw\Attributes\Route;
use bapersbw\Auth\Identity;
use bapersbw\Auth\RateLimiter;
use bapersbw\Auth\SessionGuard;
use bapersbw\Auth\TokenStore;
use bapersbw\Http\Response;
use bapersbw\Logging\SecurityLogger;
use bapersbw\PlatformModule;
use bapersbw\Webservice;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * OAuth2 endpoints, mounted under "oauth".
 *
 *   GET  /oauth/authorize   authorization-code flow: authenticate the user
 *                           (via the outward session), issue a code, redirect
 *                           back to the client with ?code=…&state=…
 *   POST /oauth/token       exchange credentials/code/refresh for tokens:
 *                             grant_type=client_credentials
 *                             grant_type=authorization_code   (+ PKCE)
 *                             grant_type=refresh_token
 *   POST /oauth/revoke      end an access or refresh token (RFC 7009)
 *
 * Scopes: /authorize and client_credentials accept `scope` (space-delimited
 * module names). Without it the client gets all its allowed scopes; asking for
 * one it is not allowed is `invalid_scope`. The token response names the
 * granted `scope`; refreshing keeps it unchanged.
 *
 * Client authentication on /token accepts HTTP Basic (client_id:client_secret)
 * or the same pair in the body. PKCE is mandatory for public clients and, when
 * used, must be S256 ("plain" is refused).
 *
 * Both endpoints are reachable anonymously — they authenticate the user (via
 * the session) and the client themselves. Failed client authentications and
 * grants are throttled per client and per address (BSI APP.3.1.A1/A7).
 */
#[AllowAnonymous]
final class OAuthWebservice extends Webservice implements PlatformModule
{
    private const THROTTLE = 'token';

    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly TokenStore $tokens,
        private readonly RateLimiter $limiter,
        private readonly SessionGuard $session,
        ?SecurityLogger $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    #[Route('GET', '/authorize')]
    public function authorize(): Response
    {
        $clientId = (string) $this->request->query('client_id', '');
        $redirectUri = (string) $this->request->query('redirect_uri', '');

        // Can't safely redirect errors to an unverified client/URI.
        if ($clientId === '' || !$this->tokens->clientExists($clientId)) {
            return $this->json(['error' => 'invalid_client'], 400);
        }
        if ($redirectUri === '' || !$this->tokens->redirectUriAllowed($clientId, $redirectUri)) {
            return $this->json(['error' => 'invalid_request', 'error_description' => 'redirect_uri not registered'], 400);
        }

        $state = $this->request->query('state');

        if ((string) $this->request->query('response_type', '') !== 'code') {
            return $this->redirect($this->appendQuery($redirectUri, ['error' => 'unsupported_response_type', 'state' => $state]));
        }

        $codeChallenge = $this->nullIfEmpty($this->request->query('code_challenge'));
        $codeChallengeMethod = $this->nullIfEmpty($this->request->query('code_challenge_method')) ?? 'plain';

        // "plain" exposes the verifier to anyone who sees the authorize URL.
        if ($codeChallenge !== null && $codeChallengeMethod !== 'S256') {
            return $this->redirect($this->appendQuery($redirectUri, [
                'error' => 'invalid_request',
                'error_description' => 'code_challenge_method must be S256',
                'state' => $state,
            ]));
        }

        // Public clients (SPAs) have no secret, so PKCE is their only protection:
        // require a code_challenge up front rather than issuing a bypassable code.
        if ($codeChallenge === null && $this->tokens->isPublicClient($clientId)) {
            return $this->redirect($this->appendQuery($redirectUri, [
                'error' => 'invalid_request',
                'error_description' => 'code_challenge required',
                'state' => $state,
            ]));
        }

        // At most the client's allowed scopes; asking for more is an error
        // rather than a silent cut, so a misconfigured app notices at once.
        $scopes = $this->tokens->grantableScopes($clientId, $this->nullIfEmpty($this->request->query('scope')));
        if ($scopes === null) {
            return $this->redirect($this->appendQuery($redirectUri, [
                'error' => 'invalid_scope',
                'error_description' => 'scope not allowed for this client',
                'state' => $state,
            ]));
        }

        // Require a logged-in human (established by SAML/LDAP → login session).
        $identity = $this->session->user();
        if (!$identity instanceof Identity || $identity->type !== Identity::TYPE_USER) {
            // Build URLs under the app's mount path so the browser stays in this app.
            $returnTo = $this->request->url('/oauth/authorize') . '?' . http_build_query($this->request->query);

            return $this->redirect($this->request->url('/login') . '?return_to=' . rawurlencode($returnTo));
        }

        $code = $this->tokens->createAuthCode(
            $clientId,
            $redirectUri,
            $identity,
            $codeChallenge,
            $codeChallenge !== null ? 'S256' : null,
            $scopes,
        );

        $this->logger->info('OAuth code issued for client {client}', [
            'request_id' => $this->request->attribute('request_id'),
            'client' => $clientId,
            'subject' => $identity->id,
            'scope' => implode(' ', $scopes),
        ]);

        return $this->redirect($this->appendQuery($redirectUri, ['code' => $code, 'state' => $state]));
    }

    #[Route('POST', '/token')]
    public function token(): Response
    {
        [$clientId, $secret] = $this->clientCredentials();
        $grant = (string) $this->request->input('grant_type', '');

        $keys = array_filter(['client' => $clientId, 'ip' => $this->request->clientIp]);
        $denied = $this->authenticateClient($clientId, $secret, $keys);
        if ($denied !== null) {
            return $denied;
        }

        // Public (secret-less) clients get PKCE-protected user flows only. PKCE
        // itself is enforced at /authorize and re-checked on code redemption.
        if ($this->tokens->isPublicClient($clientId) && !in_array($grant, ['authorization_code', 'refresh_token'], true)) {
            $this->logger->warning('Public client {client} attempted grant {grant}', [
                'request_id' => $this->request->attribute('request_id'),
                'client' => $clientId,
                'grant' => $grant,
            ]);

            return $this->json(['error' => 'unauthorized_client'], 400);
        }

        $scopes = null;
        if ($grant === 'client_credentials') {
            $scopes = $this->tokens->grantableScopes($clientId, $this->nullIfEmpty($this->request->input('scope')));
            if ($scopes === null) {
                return $this->json(['error' => 'invalid_scope'], 400);
            }
        }

        // A refresh keeps the login's scopes; a `scope` sent with it is ignored.
        $result = match ($grant) {
            'client_credentials' => $this->tokens->issueClientToken($clientId, $scopes),
            'authorization_code' => $this->tokens->redeemAuthCode(
                (string) $this->request->input('code', ''),
                $clientId,
                (string) $this->request->input('redirect_uri', ''),
                $this->nullIfEmpty($this->request->input('code_verifier')),
            ),
            'refresh_token' => $this->tokens->refresh((string) $this->request->input('refresh_token', ''), $clientId),
            default => false,
        };

        if ($result === false) {
            return $this->json(['error' => 'unsupported_grant_type'], 400);
        }
        if ($result === null) {
            $this->limiter->hit(self::THROTTLE, $keys); // a rejected code/refresh token counts as a failure
            return $this->json(['error' => 'invalid_grant'], 400);
        }

        return $this->json($result);
    }

    /**
     * End a token (RFC 7009). The client authenticates as on /token and may
     * only revoke its own tokens; the answer is 200 whether or not the token
     * existed.
     */
    #[Route('POST', '/revoke')]
    public function revoke(): Response
    {
        [$clientId, $secret] = $this->clientCredentials();
        $keys = array_filter(['client' => $clientId, 'ip' => $this->request->clientIp]);
        $denied = $this->authenticateClient($clientId, $secret, $keys);
        if ($denied !== null) {
            return $denied;
        }

        $this->tokens->revoke((string) $this->request->input('token', ''), $clientId);
        $this->logger->info('OAuth token revoked by client {client}', [
            'request_id' => $this->request->attribute('request_id'),
            'client' => $clientId,
        ]);

        return $this->ok([]);
    }

    /**
     * Authenticate the calling client: a known client that proves its secret,
     * or a public client (which has none). Returns the error response — 429
     * while locked out, 401 for bad credentials (counted) — or null when OK.
     *
     * @param array<string, string> $keys throttle keys
     */
    private function authenticateClient(string $clientId, string $secret, array $keys): ?Response
    {
        $retryAfter = $this->limiter->availableIn(self::THROTTLE, $keys);
        if ($retryAfter > 0) {
            $this->logger->warning('OAuth client {client} locked out', [
                'request_id' => $this->request->attribute('request_id'),
                'client' => $clientId,
                'ip' => $this->request->clientIp,
                'retry_after' => $retryAfter,
            ]);

            return $this->json(['error' => 'slow_down'], 429)->withHeader('Retry-After', (string) $retryAfter);
        }

        if ($clientId !== ''
            && ($this->tokens->isPublicClient($clientId) || $this->tokens->authenticateClient($clientId, $secret))
        ) {
            return null;
        }

        $this->limiter->hit(self::THROTTLE, $keys);
        $this->logger->warning('OAuth client authentication failed for {client}', [
            'request_id' => $this->request->attribute('request_id'),
            'client' => $clientId,
        ]);

        return $this->json(['error' => 'invalid_client'], 401)->withHeader('WWW-Authenticate', 'Basic');
    }

    /**
     * Extract client credentials from the Authorization: Basic header, falling
     * back to body parameters.
     *
     * @return array{0: string, 1: string} [client_id, client_secret]
     */
    private function clientCredentials(): array
    {
        $header = (string) $this->request->header('authorization', '');
        if (stripos($header, 'Basic ') === 0) {
            $decoded = base64_decode(substr($header, 6), true);
            if (is_string($decoded) && str_contains($decoded, ':')) {
                [$id, $secret] = explode(':', $decoded, 2);

                return [$id, $secret];
            }
        }

        return [
            (string) $this->request->input('client_id', ''),
            (string) $this->request->input('client_secret', ''),
        ];
    }

    /**
     * @param array<string, mixed> $params nulls are dropped
     */
    private function appendQuery(string $url, array $params): string
    {
        $params = array_filter($params, static fn ($v) => $v !== null && $v !== '');
        if ($params === []) {
            return $url;
        }

        return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($params);
    }

    private function nullIfEmpty(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
