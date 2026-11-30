<?php

declare(strict_types=1);

use bapersbw\Auth\Identity;
use bapersbw\Auth\SessionGuard;
use bapersbw\Auth\TokenStore;
use bapersbw\Http\Request;
use bapersbw\Http\View;

// Development docs: Swagger UI + live OpenAPI documents under /openapi
// (src/OpenApi/DocsWebservice.php), only with config openapi.serve.

/** @return array{0: \bapersbw\Application, 1: \bapersbw\Auth\Session} */
function docs_app(string $clientId = ''): array
{
    return test_app(['openapi' => ['serve' => true, 'client_id' => $clientId]]);
}

function docs_get(\bapersbw\Application $app, string $path, array $headers = ['host' => '127.0.0.1:8080']): \bapersbw\Http\Response
{
    return $app->handle(new Request('GET', $path, headers: $headers));
}

test('openapi docs: not mounted unless openapi.serve is on', function (): void {
    [$app] = test_app();

    assert_same(404, docs_get($app, '/openapi')->getStatus());
    assert_same(404, docs_get($app, '/openapi/api')->getStatus());
});

test('openapi docs: Swagger UI lists every document and loads only pinned, hashed scripts', function (): void {
    [$app] = docs_app('dev-client');
    $response = docs_get($app, '/openapi');
    $body = $response->getBody();
    $csp = $response->getHeaders()['Content-Security-Policy'] ?? '';

    assert_same(200, $response->getStatus(), $body);
    preg_match('~data-config="([^"]*)"~', $body, $m);
    $config = json_decode(html_entity_decode($m[1] ?? '', ENT_QUOTES), true);
    assert_same(['api', 'platform', 'users'], array_column($config['urls'], 'name'));
    assert_same('/openapi/users', $config['urls'][2]['url']);
    assert_same('dev-client', $config['clientId']);
    assert_same('http://127.0.0.1:8080/openapi/oauth2-redirect', $config['redirectUrl']);
    assert_true(str_contains($body, '<p class="notice"></p>'), 'no setup notice once a client is configured');

    assert_same(3, preg_match_all('~(?:src|href)="https://cdn\.jsdelivr\.net/npm/swagger-ui-dist@[\d.]+/[^"]+" integrity="sha384-~', $body));
    preg_match('~<script>(.*?)</script>~s', $body, $script);
    assert_true(str_contains($csp, 'script-src https://cdn.jsdelivr.net ' . View::hash($script[1] ?? '')), $csp);
    assert_true(str_contains($csp, "connect-src 'self'"), $csp);
    assert_true(!str_contains($csp, 'unsafe-eval') && !preg_match("~script-src[^;]*unsafe~", $csp), 'scripts: no unsafe-inline / unsafe-eval');
});

test('openapi docs: without a client the page says how to create one', function (): void {
    [$app] = docs_app();

    assert_true(str_contains(docs_get($app, '/openapi')->getBody(), 'php bin/console openapi:client http://127.0.0.1:8080'));
});

test('openapi docs: documents are generated live with absolute server and OAuth URLs', function (): void {
    [$app] = docs_app();
    $response = docs_get($app, '/openapi/users');
    $document = json_decode($response->getBody(), true);

    assert_same(200, $response->getStatus(), $response->getBody());
    assert_same('application/json', $response->getHeaders()['Content-Type'] ?? null);
    assert_same([['url' => 'http://127.0.0.1:8080']], $document['servers']);
    assert_same('http://127.0.0.1:8080/oauth/authorize', $document['components']['securitySchemes']['oauth2']['flows']['authorizationCode']['authorizationUrl']);

    // Same paths as the committed file, and the docs never document themselves.
    $committed = json_decode((string) file_get_contents(dirname(__DIR__) . '/docs/openapi/users.json'), true);
    assert_same(array_keys($committed['paths']), array_keys($document['paths']));
    $api = json_decode(docs_get($app, '/openapi/api')->getBody(), true);
    assert_true(array_filter(array_keys($api['paths']), static fn ($p) => str_starts_with($p, '/openapi')) === [], 'no /openapi paths');
});

test('openapi docs: an unknown document or a forged Host is handled', function (): void {
    [$app] = docs_app();

    assert_same(404, docs_get($app, '/openapi/nope')->getStatus());
    $document = json_decode(docs_get($app, '/openapi/api', ['host' => 'evil"/><x'])->getBody(), true);
    assert_same('http://localhost', $document['servers'][0]['url']);
});

test('openapi docs: the redirect page allows only its own script', function (): void {
    [$app] = docs_app();
    $response = docs_get($app, '/openapi/oauth2-redirect');
    preg_match('~<script>(.*?)</script>~s', $response->getBody(), $script);

    assert_same(200, $response->getStatus());
    assert_true(str_contains($response->getHeaders()['Content-Security-Policy'] ?? '', 'script-src ' . View::hash($script[1] ?? '')));
});

test('openapi docs: "Authorize" as the Swagger client yields a token that can call the module', function (): void {
    [$app] = docs_app();
    $redirectUri = 'http://127.0.0.1:8080/openapi/oauth2-redirect';
    $client = $app->container->get(TokenStore::class)->createPublicClient('Swagger UI (development)', [$redirectUri], ['users']);
    $app->container->get(\bapersbw\Modules\Users\UsersRepository::class)->add('alice');
    $app->container->get(SessionGuard::class)->login(new Identity('alice', Identity::TYPE_USER, 'Alice'));

    [$verifier, $challenge] = pkce_pair();
    $authorize = $app->handle(new Request('GET', '/oauth/authorize', query: [
        'response_type' => 'code',
        'client_id' => $client['client_id'],
        'redirect_uri' => $redirectUri,
        'state' => 's1',
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
        'scope' => 'users',
    ]));
    $location = $authorize->getHeaders()['Location'] ?? '';
    assert_true(str_starts_with($location, $redirectUri . '?'), $location);
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    // What Swagger UI posts: client_id in the body, no secret.
    $token = $app->handle(new Request('POST', '/oauth/token', body: [
        'grant_type' => 'authorization_code',
        'code' => $query['code'] ?? '',
        'redirect_uri' => $redirectUri,
        'code_verifier' => $verifier,
        'client_id' => $client['client_id'],
    ]));
    assert_same(200, $token->getStatus(), $token->getBody());

    $accessToken = json_decode($token->getBody(), true)['access_token'];
    assert_same(200, bearer_get($app, '/users/me', $accessToken));
});
