<?php

declare(strict_types=1);

use bapersbw\Auth\Identity;
use bapersbw\Auth\SamlLoginProvider;
use bapersbw\Auth\Session;
use bapersbw\Auth\SessionGuard;
use bapersbw\Auth\TokenStore;
use bapersbw\Http\Request;
use bapersbw\Modules\Users\UsersRepository;

// BSI IT-Grundschutz CON.10 / APP.3.1 measures. See docs/security.md.

// ---- CON.10.A2: deny by default ---------------------------------------------

test('a route without #[Authorize] requires authentication', function (): void {
    client()->get('/users')->assertStatus(401);
});

test('a failed policy does not name the policy', function (): void {
    $response = client()->get('/users');
    assert_true(!str_contains($response->body(), 'authenticated'), 'policy name must not leak: ' . $response->body());
});

// ---- CON.10.A1 / A6: throttling ---------------------------------------------

test('an anonymous API call is told to bring a bearer token', function (): void {
    client()->get('/users')->assertStatus(401)->assertHeader('WWW-Authenticate', 'Bearer');
});

test('an account is locked after 5 failed logins (429 + Retry-After)', function (): void {
    $client = client();
    for ($i = 0; $i < 5; $i++) {
        ldap_login($client, 'devuser', 'wrong')->assertStatus(401);
    }

    ldap_login($client, 'devuser', 'wrong')->assertStatus(429)->assertHeader('Retry-After');
    // Locked even with the right password until the window ends.
    ldap_login($client, 'devuser', 'secret')->assertStatus(429);
});

test('a successful login clears the failure count', function (): void {
    $client = client();
    for ($i = 0; $i < 4; $i++) {
        ldap_login($client, 'devuser', 'wrong')->assertStatus(401);
    }
    ldap_login($client)->assertOk();

    for ($i = 0; $i < 4; $i++) {
        ldap_login($client, 'devuser', 'wrong')->assertStatus(401);
    }
    ldap_login($client)->assertOk();
});

test('one address is locked after 20 failures across accounts', function (): void {
    [$app] = test_app();

    $attempt = static fn (string $user) => $app->handle(new Request(
        'POST',
        '/login/ldap/callback',
        body: ['username' => $user, 'password' => 'x'],
        clientIp: '203.0.113.7',
    ));

    for ($i = 0; $i < 20; $i++) {
        assert_same(401, $attempt('user' . $i)->getStatus());
    }
    assert_same(429, $attempt('someone-else')->getStatus());
});

// ---- CON.10.A3: login session lifetime --------------------------------------

test('an idle login session expires and its data is deleted', function (): void {
    $session = new Session(native: false);
    $guard = new SessionGuard($session, idleTimeout: 60);
    $guard->login(new Identity('alice'));
    $session->set('_auth_last_activity', time() - 61);

    assert_same(null, $guard->user());
    assert_same(null, $session->get('_auth_identity'), 'expired session data is deleted');
});

test('a login session expires after the absolute timeout despite activity', function (): void {
    $session = new Session(native: false);
    $guard = new SessionGuard($session, absoluteTimeout: 3600);
    $guard->login(new Identity('alice'));
    $session->set('_auth_logged_in_at', time() - 3601);

    assert_same(null, $guard->user());
});

test('activity within the idle timeout keeps the login session alive', function (): void {
    $session = new Session(native: false);
    $guard = new SessionGuard($session, idleTimeout: 60);
    $guard->login(new Identity('alice'));
    $session->set('_auth_last_activity', time() - 59);

    assert_true($guard->user() instanceof Identity);
});

// ---- CON.10.A14 / APP.3.1.A21: response headers -----------------------------

test('responses carry the security headers', function (): void {
    $response = client()->get('/login/whoami');

    $response->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Cache-Control', 'no-store')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Content-Type', 'application/json; charset=utf-8');
    assert_true(str_contains((string) $response->header('Content-Security-Policy'), "default-src 'none'"));
    assert_same(null, $response->header('Strict-Transport-Security'), 'no HSTS over plain HTTP');
});

test('HSTS is sent on HTTPS requests', function (): void {
    [$app] = test_app();
    $response = $app->handle(new Request('GET', '/login/whoami', secure: true));

    assert_true(str_contains($response->getHeaders()['Strict-Transport-Security'] ?? '', 'max-age=31536000'));
});

test('the login form gets a CSP that allows posting to itself only', function (): void {
    $csp = (string) client()->get('/login')->header('Content-Security-Policy');
    assert_true(str_contains($csp, "form-action 'self'") && str_contains($csp, "default-src 'none'"), $csp);
});

// ---- CON.10.A7 / A10: no sensitive data in responses ------------------------

test('whoami does not expose directory attributes', function (): void {
    $body = client()
        ->actingAs(new Identity('alice', attributes: ['mail' => 'alice@example.test']))
        ->get('/login/whoami')->assertOk()->body();
    assert_true(!str_contains($body, 'alice@example.test'), 'attributes must not be returned: ' . $body);
});

test('the login response does not expose directory attributes', function (): void {
    $body = ldap_login(client())->assertOk()->body();
    assert_true(!str_contains($body, 'dev@example.test'), 'attributes must not be returned: ' . $body);
});

test('server errors are generic outside debug mode', function (): void {
    // SAML is enabled but unconfigured in tests: building it fails with details.
    $body = client()->get('/login/saml')->assertStatus(500)->body();
    assert_true(!str_contains($body, 'idp_'), 'configuration details must not leak: ' . $body);
});

// ---- OAuth: PKCE S256 only, token endpoint throttling, revocation ------------

test('PKCE "plain" is refused at /authorize', function (): void {
    [$app, $session, $client] = oauth_app();
    $app->container->get(SessionGuard::class)->login(new Identity('alice'));

    $response = $app->handle(new Request('GET', '/oauth/authorize', query: [
        'response_type' => 'code',
        'client_id' => $client['client_id'],
        'redirect_uri' => 'https://app.example/callback',
        'code_challenge' => 'abc',
        'code_challenge_method' => 'plain',
    ]));

    assert_same(302, $response->getStatus());
    assert_true(str_contains($response->getHeaders()['Location'] ?? '', 'error=invalid_request'));
});

test('an invalid bearer token is rejected even with a login session', function (): void {
    [$app] = oauth_app();
    $app->container->get(SessionGuard::class)->login(new Identity('alice'));

    $response = $app->handle(new Request('GET', '/login/whoami', headers: ['authorization' => 'Bearer not-a-real-token']));
    assert_same(401, $response->getStatus());
});

test('an expired login session makes /authorize ask for login again', function (): void {
    [$app, $session, $client] = oauth_app();
    $app->container->get(SessionGuard::class)->login(new Identity('alice'));
    $session->set('_auth_last_activity', time() - 100000);

    $response = $app->handle(new Request('GET', '/oauth/authorize', query: [
        'response_type' => 'code',
        'client_id' => $client['client_id'],
        'redirect_uri' => 'https://app.example/callback',
    ]));
    assert_true(str_contains($response->getHeaders()['Location'] ?? '', '/login?return_to='), 'should bounce to login');
});

test('the token endpoint locks a client after 10 failed authentications', function (): void {
    [$app, , $client] = oauth_app();
    $bad = 'Basic ' . base64_encode($client['client_id'] . ':wrong-secret');
    $call = static fn () => $app->handle(new Request('POST', '/oauth/token', body: [
        'grant_type' => 'client_credentials',
    ], headers: ['authorization' => $bad]));

    for ($i = 0; $i < 10; $i++) {
        assert_same(401, $call()->getStatus());
    }
    assert_same(429, $call()->getStatus());
});

/** Run the authorization-code flow for alice and return the token response. */
function alice_tokens(): array
{
    [$app, , $client] = oauth_app();
    $store = $app->container->get(TokenStore::class);
    $code = $store->createAuthCode($client['client_id'], 'https://app.example/callback', new Identity('alice'), null, null);

    return [$app, $client, $store->redeemAuthCode($code, $client['client_id'], 'https://app.example/callback', null)];
}

test('POST /oauth/revoke ends an access token (CON.10.A3)', function (): void {
    [$app, $client, $tokens] = alice_tokens();
    $bearer = ['authorization' => 'Bearer ' . $tokens['access_token']];
    assert_same(200, $app->handle(new Request('GET', '/login/whoami', headers: $bearer))->getStatus());

    $revoke = $app->handle(new Request('POST', '/oauth/revoke', body: ['token' => $tokens['access_token']], headers: [
        'authorization' => 'Basic ' . base64_encode($client['client_id'] . ':' . $client['client_secret']),
    ]));
    assert_same(200, $revoke->getStatus());
    assert_same(401, $app->handle(new Request('GET', '/login/whoami', headers: $bearer))->getStatus());
});

test('POST /oauth/revoke needs client authentication', function (): void {
    [$app, $client, $tokens] = alice_tokens();
    $revoke = $app->handle(new Request('POST', '/oauth/revoke', body: [
        'token' => $tokens['access_token'],
        'client_id' => $client['client_id'],
        'client_secret' => 'wrong',
    ]));
    assert_same(401, $revoke->getStatus());
});

test('refreshing never extends a login beyond its maximum lifetime', function (): void {
    [$app, $client, $tokens] = alice_tokens();
    $db = $app->container->get(\bapersbw\Database\Connection::class);
    $before = (int) $db->selectOne('SELECT expires_at FROM oauth_refresh_tokens')['expires_at'];

    $refreshed = $app->container->get(TokenStore::class)->refresh($tokens['refresh_token'], $client['client_id']);
    assert_true(is_array($refreshed));
    $after = (int) $db->selectOne('SELECT expires_at FROM oauth_refresh_tokens')['expires_at'];
    assert_same($before, $after, 'the rotated refresh token keeps the original expiry');
});

// ---- CON.10.A4: redirects ---------------------------------------------------

test('return_to only accepts same-origin paths', function (): void {
    foreach (['//evil.example', '/\\evil.example', "/\t/evil.example", "/a\n", 'https://evil.example'] as $target) {
        $response = ldap_login_to(client(), $target);
        assert_same(200, $response->status(), 'unsafe return_to must not redirect: ' . json_encode($target));
    }
    assert_same(302, ldap_login_to(client(), '/oauth/authorize?x=1')->status());
});

function ldap_login_to(\bapersbw\Testing\TestClient $client, string $returnTo): \bapersbw\Testing\TestResponse
{
    return $client->post('/login/ldap/callback', ['username' => 'devuser', 'password' => 'secret', 'return_to' => $returnTo]);
}

// ---- SAML: the response must answer this browser's AuthnRequest -------------

/** Minimal settings that let onelogin build an AuthnRequest (no real IdP involved). */
function saml_config(): array
{
    return ['auth' => ['saml' => ['settings' => ['idp' => [
        'entityId' => 'https://idp.example',
        'singleSignOnService' => ['url' => 'https://idp.example/sso'],
        'x509cert' => 'MIICdummy',
    ]]]]];
}

test('SAML login remembers its AuthnRequest in a cross-site-capable cookie', function (): void {
    [$app] = test_app(saml_config());
    $https = $app->handle(new Request('GET', '/login/saml', secure: true));

    assert_same(302, $https->getStatus());
    assert_true(str_starts_with($https->getHeaders()['Location'] ?? '', 'https://idp.example/sso?SAMLRequest='));
    $cookie = $https->getHeaders()['Set-Cookie'] ?? '';
    assert_true(str_contains($cookie, SamlLoginProvider::REQUEST_COOKIE . '=ONELOGIN_'), $cookie);
    assert_true(str_contains($cookie, 'SameSite=None') && str_contains($cookie, 'Secure') && str_contains($cookie, 'HttpOnly'), $cookie);
});

test('a SAML response without a pending AuthnRequest is rejected', function (): void {
    [$app] = test_app(saml_config());
    $response = $app->handle(new Request('POST', '/login/saml/callback', body: ['SAMLResponse' => 'x']));

    assert_same(401, $response->getStatus());
    assert_true(str_contains($response->getBody(), 'Authentication failed.'));
});

// ---- CON.10.A9: column names can't carry SQL --------------------------------

test('repository rejects column names that are not plain identifiers', function (): void {
    [$app] = test_app();
    $users = $app->container->get(UsersRepository::class);

    assert_throws(\InvalidArgumentException::class, fn () => $users->create(['username' => 'a', 'email) VALUES (1); --' => 'x']));
    assert_throws(\InvalidArgumentException::class, fn () => $users->where(['1=1 OR username' => 'x']));
    assert_true($users->create(['username' => 'ada']) !== '');
});

test('SAML SP metadata is published for registering the service at the IdP', function (): void {
    [$app] = test_app(saml_config());
    $response = $app->handle(new Request('GET', '/login/saml/metadata'));

    assert_same(200, $response->getStatus(), $response->getBody());
    assert_true(str_contains($response->getHeaders()['Content-Type'] ?? '', 'samlmetadata+xml'));
    assert_true(str_contains($response->getBody(), 'https://service.example.com/login/saml/callback'));
});

test('SAML metadata is 404 when SAML is not enabled', function (): void {
    $config = test_config();
    $config['auth']['enabled'] = ['ldap']; // (test_config merges lists by index)

    client($config)->get('/login/saml/metadata')->assertStatus(404);
});
