<?php

declare(strict_types=1);

use bapersbw\Auth\Identity;

test('LDAP dev login succeeds with valid credentials', function (): void {
    ldap_login(client())
        ->assertOk()
        ->assertJsonContains([
            'authenticated' => true,
            'identity' => ['id' => 'devuser', 'provider' => 'ldap', 'type' => 'user'],
        ]);
});

test('the login session is not an API credential', function (): void {
    $client = client();
    ldap_login($client)->assertOk();

    // Same client, same session cookie — but the API only accepts bearer tokens.
    $client->get('/login/whoami')->assertStatus(401)->assertHeader('WWW-Authenticate', 'Bearer');
    $client->get('/users')->assertStatus(401);
});

test('LDAP dev login rejects bad credentials with 401', function (): void {
    ldap_login(client(), 'devuser', 'wrong')->assertStatus(401);
});

test('whoami is 401 without a session', function (): void {
    client()->get('/login/whoami')->assertStatus(401);
});

test('logout ends the login session', function (): void {
    $client = client();
    ldap_login($client)->assertOk();
    $client->post('/login/logout')->assertOk()->assertJsonContains(['logged_out' => true]);
});

test('GET /login begins the default (ldap) provider flow', function (): void {
    $response = client()->get('/login');
    $response->assertOk()->assertHeader('Content-Type', 'text/html; charset=utf-8');
    assert_true(str_contains($response->body(), '/login/ldap/callback'), 'login form should post to the ldap callback');
});

test('a disabled provider is rejected', function (): void {
    $config = test_config();
    $config['auth']['enabled'] = ['ldap']; // saml disabled
    client($config)->get('/login/saml')->assertStatus(404);
});

test('actingAs authenticates with a bearer token, bypassing the login flow', function (): void {
    client()
        ->actingAs(new Identity('alice', displayName: 'Alice', roles: ['admin']))
        ->get('/login/whoami')
        ->assertOk()
        ->assertJsonContains(['identity' => ['id' => 'alice', 'display_name' => 'Alice']]);
});

// Inward OAuth2 (DB-backed, short-lived tokens) is covered end to end in
// tests/oauth_test.php; the BSI hardening (lockout, timeouts, headers)
// in tests/security_test.php.
