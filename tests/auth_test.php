<?php

declare(strict_types=1);

use bapersbw\Auth\Identity;
use bapersbw\Http\Request;
use bapersbw\Http\View;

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

test('the login form inlines its CSS/JS and allows exactly those by hash', function (): void {
    $response = client()->get('/login', ['return_to' => '"><script>x</script>']);
    $body = $response->body();
    $csp = $response->header('Content-Security-Policy');
    assert_true(!str_contains($body, '<script>x</script>'), 'return_to must be escaped');

    preg_match('~<style>(.*?)</style>~s', $body, $style);
    preg_match('~<script>(.*?)</script>~s', $body, $script);
    assert_true(trim($style[1] ?? '') !== '' && str_contains($csp, "style-src 'self' " . View::hash($style[1])), 'CSS should be allowed by hash');
    assert_true(trim($script[1] ?? '') !== '' && str_contains($csp, 'script-src ' . View::hash($script[1])), 'JS should be allowed by hash');
    assert_true(str_contains($csp, "form-action 'self'"), 'the form may post back to us');
    assert_true(!str_contains($csp, 'unsafe-inline'), 'no unsafe-inline');
});

test('views.paths override a view, with its own CSS', function (): void {
    $dir = sys_get_temp_dir() . '/views_' . bin2hex(random_bytes(4));
    mkdir($dir . '/ldap-login', 0777, true);
    file_put_contents($dir . '/ldap-login/page.html', '<p>custom {{action}}</p><style>{{css}}</style>');
    // Windows line endings + BOM: the browser hashes the LF-normalised text.
    file_put_contents($dir . '/ldap-login/page.css', "\xEF\xBB\xBFp{\r\ncolor:red}\r\n");

    try {
        $config = test_config();
        $config['views']['paths'] = [$dir];
        $response = client($config)->get('/login');
        assert_true(str_starts_with($response->body(), '<p>custom '), 'the override should win');
        $csp = (string) $response->header('Content-Security-Policy');
        assert_true(str_contains($response->body(), "<style>p{\ncolor:red}\n</style>"), 'CSS inlined with LF line endings');
        assert_true(str_contains($csp, "style-src 'self' " . View::hash("p{\ncolor:red}\n")), 'hash of the normalised CSS');
        assert_true(!str_contains($csp, 'script-src'), 'no page.js → no script-src');
    } finally {
        array_map('unlink', glob($dir . '/ldap-login/*') ?: []);
        rmdir($dir . '/ldap-login');
        rmdir($dir);
    }
});

test('View rejects traversal names and reserved placeholders', function (): void {
    $view = new View();
    $request = new Request('GET', '/login');
    assert_throws(RuntimeException::class, fn () => $view->render($request, '../config'));
    assert_throws(RuntimeException::class, fn () => $view->render($request, 'nope'));
    assert_throws(RuntimeException::class, fn () => $view->render($request, 'ldap-login', ['js' => 'alert(1)']));
});

test('{{assets}} points at public/assets, also when base_path names index.php', function (): void {
    $dir = sys_get_temp_dir() . '/views_' . bin2hex(random_bytes(4));
    mkdir($dir . '/demo', 0777, true);
    file_put_contents($dir . '/demo/page.html', '<img src="{{assets}}/logo.svg"><style>{{css}}</style>');
    file_put_contents($dir . '/demo/page.css', 'body{background:url({{assets}}/bg.png)}');

    try {
        $view = new View([$dir]);
        foreach (['' => '', '/foo/ws/public' => '/foo/ws/public', '/foo/ws/public/index.php' => '/foo/ws/public'] as $base => $public) {
            $response = $view->render(new Request('GET', '/', basePath: $base), 'demo');
            $css = 'body{background:url(' . $public . '/assets/bg.png)}';
            assert_same('<img src="' . $public . '/assets/logo.svg"><style>' . $css . '</style>', $response->getBody());
            $csp = $response->getHeaders()['Content-Security-Policy'] ?? '';
            assert_true(str_contains($csp, "img-src 'self' data:"), 'same-site images allowed');
            assert_true(str_contains($csp, "style-src 'self' " . View::hash($css)), 'hash covers the substituted CSS');
        }
    } finally {
        array_map('unlink', glob($dir . '/demo/*') ?: []);
        rmdir($dir . '/demo');
        rmdir($dir);
    }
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
