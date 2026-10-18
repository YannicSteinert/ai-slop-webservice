<?php

declare(strict_types=1);

use bapersbw\Application;
use bapersbw\Auth\Identity;
use bapersbw\Auth\Session;
use bapersbw\Auth\SessionGuard;
use bapersbw\Auth\TokenStore;
use bapersbw\Http\Request;

// The OAuth flows run against a migrated in-memory sqlite database
// (MSSQL is the production target; the migrations cover both).

/** @return array{0: Application, 1: Session, 2: array{client_id:string,client_secret:string}} */
function oauth_app(string $redirectUri = 'https://app.example/callback'): array
{
    [$app, $session] = test_app();
    $client = $app->container->get(TokenStore::class)->createClient('Test Client', [$redirectUri]);

    return [$app, $session, $client];
}

function pkce_pair(): array
{
    $verifier = bin2hex(random_bytes(32));
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

    return [$verifier, $challenge];
}

function basic_header(array $client): string
{
    return 'Basic ' . base64_encode($client['client_id'] . ':' . $client['client_secret']);
}

/** Drive GET /oauth/authorize (with a logged-in user) and return the issued code. */
function authorize_code(Application $app, Session $session, array $client, string $redirectUri, string $challenge): string
{
    $app->container->get(SessionGuard::class)->login(new Identity('alice', Identity::TYPE_USER, 'Alice'));

    $response = $app->handle(new Request('GET', '/oauth/authorize', query: [
        'response_type' => 'code',
        'client_id' => $client['client_id'],
        'redirect_uri' => $redirectUri,
        'state' => 'xyz',
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
    ]));

    assert_same(302, $response->getStatus(), $response->getBody());
    $location = $response->getHeaders()['Location'] ?? '';
    assert_true(str_contains($location, 'state=xyz'), 'state is echoed back');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $q);

    return (string) ($q['code'] ?? '');
}

test('client_credentials issues a token that validates to the client', function (): void {
    [$app] = test_app();
    $store = $app->container->get(TokenStore::class);
    $client = $store->createClient('Svc', []);

    $token = $store->issueClientToken($client['client_id']);
    $identity = $store->validate($token['access_token']);
    assert_true($identity !== null && $identity->type === 'client' && $identity->id === $client['client_id']);
});

test('authorize without a session redirects to login', function (): void {
    [$app, , $client] = oauth_app();

    $response = $app->handle(new Request('GET', '/oauth/authorize', query: [
        'response_type' => 'code',
        'client_id' => $client['client_id'],
        'redirect_uri' => 'https://app.example/callback',
    ]));

    assert_same(302, $response->getStatus());
    assert_true(str_contains($response->getHeaders()['Location'] ?? '', '/login?return_to='), 'should bounce to login');
});

test('authorize rejects an unregistered redirect_uri', function (): void {
    [$app, , $client] = oauth_app();

    $response = $app->handle(new Request('GET', '/oauth/authorize', query: [
        'response_type' => 'code',
        'client_id' => $client['client_id'],
        'redirect_uri' => 'https://evil.example/steal',
    ]));

    assert_same(400, $response->getStatus());
});

test('authorization_code + PKCE issues user tokens usable as a bearer', function (): void {
    [$app, $session, $client] = oauth_app();
    $redirectUri = 'https://app.example/callback';
    [$verifier, $challenge] = pkce_pair();

    $code = authorize_code($app, $session, $client, $redirectUri, $challenge);
    assert_true($code !== '', 'authorize should return a code');

    $token = $app->handle(new Request('POST', '/oauth/token', body: [
        'grant_type' => 'authorization_code',
        'code' => $code,
        'redirect_uri' => $redirectUri,
        'code_verifier' => $verifier,
    ], headers: ['authorization' => basic_header($client)]));

    assert_same(200, $token->getStatus(), $token->getBody());
    $data = json_decode($token->getBody(), true);
    assert_true(!empty($data['access_token']) && !empty($data['refresh_token']), 'both tokens returned');

    // The access token represents the USER, not the client.
    $whoami = $app->handle(new Request('GET', '/login/whoami', headers: ['authorization' => 'Bearer ' . $data['access_token']]));
    assert_same(200, $whoami->getStatus(), $whoami->getBody());
    assert_true(str_contains($whoami->getBody(), '"id":"alice"') && str_contains($whoami->getBody(), '"type":"user"'));
});

test('a wrong PKCE verifier is rejected as invalid_grant', function (): void {
    [$app, $session, $client] = oauth_app();
    $redirectUri = 'https://app.example/callback';
    [, $challenge] = pkce_pair();

    $code = authorize_code($app, $session, $client, $redirectUri, $challenge);

    $token = $app->handle(new Request('POST', '/oauth/token', body: [
        'grant_type' => 'authorization_code',
        'code' => $code,
        'redirect_uri' => $redirectUri,
        'code_verifier' => 'the-wrong-verifier',
    ], headers: ['authorization' => basic_header($client)]));

    assert_same(400, $token->getStatus());
    assert_true(str_contains($token->getBody(), 'invalid_grant'));
});

test('refresh_token rotates for a fresh access token', function (): void {
    [$app, $session, $client] = oauth_app();
    $redirectUri = 'https://app.example/callback';
    [$verifier, $challenge] = pkce_pair();

    $code = authorize_code($app, $session, $client, $redirectUri, $challenge);
    $first = json_decode($app->handle(new Request('POST', '/oauth/token', body: [
        'grant_type' => 'authorization_code',
        'code' => $code,
        'redirect_uri' => $redirectUri,
        'code_verifier' => $verifier,
    ], headers: ['authorization' => basic_header($client)]))->getBody(), true);

    $refreshed = $app->handle(new Request('POST', '/oauth/token', body: [
        'grant_type' => 'refresh_token',
        'refresh_token' => $first['refresh_token'],
    ], headers: ['authorization' => basic_header($client)]));

    assert_same(200, $refreshed->getStatus(), $refreshed->getBody());
    $data = json_decode($refreshed->getBody(), true);
    assert_true(!empty($data['access_token']) && !empty($data['refresh_token']));

    $whoami = $app->handle(new Request('GET', '/login/whoami', headers: ['authorization' => 'Bearer ' . $data['access_token']]));
    assert_same(200, $whoami->getStatus(), 'refreshed token still identifies the user');

    // The old refresh token is now spent (rotation).
    $reuse = $app->handle(new Request('POST', '/oauth/token', body: [
        'grant_type' => 'refresh_token',
        'refresh_token' => $first['refresh_token'],
    ], headers: ['authorization' => basic_header($client)]));
    assert_same(400, $reuse->getStatus(), 'a rotated refresh token cannot be reused');
});

test('token endpoint rejects a bad client with 401', function (): void {
    [$app] = oauth_app();

    $response = $app->handle(new Request('POST', '/oauth/token', body: [
        'grant_type' => 'client_credentials',
    ], headers: ['authorization' => 'Basic ' . base64_encode('nope:nope')]));

    assert_same(401, $response->getStatus());
    assert_true(str_contains($response->getBody(), 'invalid_client'));
});

test('token endpoint rejects an unsupported grant type with 400', function (): void {
    [$app, , $client] = oauth_app();

    $response = $app->handle(new Request('POST', '/oauth/token', body: [
        'grant_type' => 'password',
    ], headers: ['authorization' => basic_header($client)]));

    assert_same(400, $response->getStatus());
    assert_true(str_contains($response->getBody(), 'unsupported_grant_type'));
});

// ---- Replay detection (RFC 9700): token families ------------------------------

/** A user login via authorization code: [store, client_id, first token pair]. */
function family_login(): array
{
    [$app] = test_app();
    $store = $app->container->get(TokenStore::class);
    $client = $store->createPublicClient('SPA', ['https://spa.example/cb']);
    $code = $store->createAuthCode($client['client_id'], 'https://spa.example/cb', new Identity('alice'), null, null);
    $tokens = $store->redeemAuthCode($code, $client['client_id'], 'https://spa.example/cb', null);
    assert_true(is_array($tokens), 'login works');

    return [$store, $client['client_id'], $tokens, $code];
}

test('a reused refresh token revokes the whole token family', function (): void {
    [$store, $clientId, $first] = family_login();

    $second = $store->refresh($first['refresh_token'], $clientId);
    assert_true(is_array($second), 'first refresh works');

    // The old refresh token shows up again: someone kept a copy.
    assert_same(null, $store->refresh($first['refresh_token'], $clientId));

    assert_same(null, $store->validate($second['access_token']), 'current access token revoked');
    assert_same(null, $store->refresh($second['refresh_token'], $clientId), 'current refresh token revoked');
});

test('a replayed authorization code revokes the tokens issued from it', function (): void {
    [$store, $clientId, $tokens, $code] = family_login();

    assert_same(null, $store->redeemAuthCode($code, $clientId, 'https://spa.example/cb', null));
    assert_same(null, $store->validate($tokens['access_token']));
});

test('revoking a refresh token on logout ends its access tokens too', function (): void {
    [$store, $clientId, $tokens] = family_login();

    $store->revoke($tokens['refresh_token'], $clientId);

    assert_same(null, $store->validate($tokens['access_token']));
});

test('separate logins are separate families', function (): void {
    [$store, $clientId, $one] = family_login();
    $code = $store->createAuthCode($clientId, 'https://spa.example/cb', new Identity('alice'), null, null);
    $two = $store->redeemAuthCode($code, $clientId, 'https://spa.example/cb', null);

    $store->revoke($one['refresh_token'], $clientId);

    assert_true($store->validate($two['access_token']) !== null, 'the other login (e.g. another app) survives');
});

test('deleting a client revokes its tokens', function (): void {
    [$store, $clientId, $tokens] = family_login();

    assert_same(1, count(array_filter($store->listClients(), static fn ($c) => $c['client_id'] === $clientId && $c['public'])));
    assert_true($store->deleteClient($clientId));
    assert_same(null, $store->validate($tokens['access_token']));
    assert_true(!$store->deleteClient($clientId), 'unknown the second time');
});

test('browser logout ends the login session and returns to a registered URI only', function (): void {
    [$app, , $client] = oauth_app('https://app.example/callback');
    $guard = $app->container->get(SessionGuard::class);

    $guard->login(new Identity('alice'));
    $back = $app->handle(new Request('GET', '/login/logout', query: [
        'client_id' => $client['client_id'],
        'post_logout_redirect_uri' => 'https://app.example/callback',
    ]));
    assert_same(302, $back->getStatus());
    assert_same('https://app.example/callback', $back->getHeaders()['Location'] ?? null);
    assert_same(null, $guard->user(), 'login session ended');

    $guard->login(new Identity('alice'));
    $evil = $app->handle(new Request('GET', '/login/logout', query: [
        'client_id' => $client['client_id'],
        'post_logout_redirect_uri' => 'https://evil.example/',
    ]));
    assert_same(200, $evil->getStatus(), 'no open redirect');
    assert_same(null, $guard->user());
});
