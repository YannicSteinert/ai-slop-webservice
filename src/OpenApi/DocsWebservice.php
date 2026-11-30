<?php

declare(strict_types=1);

namespace bapersbw\OpenApi;

use bapersbw\Attributes\AllowAnonymous;
use bapersbw\Attributes\Route;
use bapersbw\Exceptions\HttpException;
use bapersbw\Http\Response;
use bapersbw\Http\View;
use bapersbw\Webservice;

/**
 * Development only: Swagger UI and the OpenAPI documents of this deployment,
 * mounted under "openapi" when config `openapi.serve` is on (config:check
 * flags it as an error). It is not in config/modules.php, so it is neither
 * documented nor mounted anywhere else.
 *
 *   GET /openapi                     Swagger UI over the documents below
 *   GET /openapi/oauth2-redirect     where the sign-in popup returns with the code
 *   GET /openapi/{name}              the document docs/openapi/{name}.json would hold
 *                                    (api, platform, an app module), generated from
 *                                    the routes on each request, so always current
 *
 * "Authorize" in Swagger UI runs the normal authorization-code flow with PKCE
 * (/oauth/authorize → login → /oauth/token) for the public client in
 * `openapi.client_id` (php bin/console openapi:client <base-url>). The token
 * then carries real scopes and roles, so "Try it out" sees what an app sees.
 *
 * Swagger UI itself comes from a pinned CDN build with subresource integrity,
 * so nothing of it ships in vendor/.
 */
#[AllowAnonymous]
final class DocsWebservice extends Webservice
{
    /** The first URL segment it is mounted under. */
    public const MOUNT = 'openapi';

    private const CDN = 'https://cdn.jsdelivr.net/npm/swagger-ui-dist@5.17.14/';

    /** file => SRI hash of that file in the pinned build. */
    private const ASSETS = [
        'swagger-ui.css' => 'sha384-wxLW6kwyHktdDGr6Pv1zgm/VGJh99lfUbzSn6HNHBENZlCN7W602k9VkGdxuFvPn',
        'swagger-ui-bundle.js' => 'sha384-wmyclcVGX/WhUkdkATwhaK1X1JtiNrr2EoYJ+diV3vj4v6OC5yCeSu+yW13SYJep',
        'swagger-ui-standalone-preset.js' => 'sha384-2YH8WDRaj7V2OqU/trsmzSagmk/E2SutiCsGkdgoQwC9pNUJV1u/141DHB6jgs8t',
    ];

    /** @param array<string, class-string> $modules the modules this deployment serves */
    public function __construct(
        private readonly array $modules,
        private readonly View $view,
        private readonly string $clientId = '',
    ) {
    }

    #[Route('GET', '/')]
    public function ui(): Response
    {
        $urls = [];
        foreach (array_keys(OpenApiGenerator::documents($this->modules)) as $name) {
            $urls[] = ['name' => $name, 'url' => $this->request->url('/' . self::MOUNT . '/' . $name)];
        }

        $base = $this->baseUrl();
        $notice = $this->clientId !== '' ? '' : 'No OAuth client is set up, so "Authorize" fails. Run '
            . "php bin/console openapi:client {$base} and put the client_id it prints into "
            . "config/config.local.php under 'openapi' => ['client_id' => '…'].";

        $vars = [
            'config' => json_encode([
                'urls' => $urls,
                'clientId' => $this->clientId,
                'redirectUrl' => $base . '/' . self::MOUNT . '/oauth2-redirect',
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'notice' => $notice,
        ];
        foreach (self::ASSETS as $file => $integrity) {
            $key = str_replace(['.', '-'], '_', $file);
            $vars[$key] = self::CDN . $file;
            $vars[$key . '_integrity'] = $integrity;
        }

        $cdn = 'https://cdn.jsdelivr.net';

        return $this->view->render($this->request, 'openapi', $vars, [
            'script-src' => $cdn,
            // Swagger UI sets style attributes. Styles only; scripts stay SRI + hash.
            'style-src' => $cdn . " 'unsafe-inline'",
            'connect-src' => "'self'", // the documents, "Try it out" and /oauth/token
        ]);
    }

    #[Route('GET', '/oauth2-redirect')]
    public function oauth2Redirect(): Response
    {
        return $this->view->render($this->request, 'openapi-oauth2-redirect');
    }

    /** No ".json" in the URL: `php -S` would treat it as a missing static file. */
    #[Route('GET', '/{name:[a-z0-9_-]+}')]
    public function document(string $name): Response
    {
        $documents = OpenApiGenerator::documents($this->modules);
        if (!isset($documents[$name])) {
            throw new HttpException(404, "No OpenAPI document [{$name}].");
        }

        [$title, $modules] = $documents[$name];
        $generator = new OpenApiGenerator(title: $title, server: $this->baseUrl());

        return new Response(OpenApiGenerator::toJson($generator->generate($modules)), 200, [
            'Content-Type' => 'application/json',
        ]);
    }

    /**
     * The API's absolute URL as the browser reached it, e.g.
     * "http://127.0.0.1:8080": the documents' server, the OAuth URLs and the
     * redirect URI must be absolute and match what the client registered.
     */
    private function baseUrl(): string
    {
        $host = (string) $this->request->header('host', 'localhost');
        if (preg_match('/^[A-Za-z0-9.\-]+(:\d+)?$|^\[[0-9A-Fa-f:.]+\](:\d+)?$/', $host) !== 1) {
            $host = 'localhost';
        }

        return ($this->request->secure ? 'https' : 'http') . '://' . $host . $this->request->url('');
    }
}
