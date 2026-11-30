<?php

declare(strict_types=1);

namespace bapersbw\Http;

use RuntimeException;

/**
 * Renders the few server-side HTML pages (e.g. the LDAP login form).
 *
 * A view is a directory `<name>/` holding page.html plus optional page.css and
 * page.js. The directories in `views.paths` are searched before
 * resources/views, and the first one containing `<name>/page.html` supplies
 * all three files, so an override is self-contained.
 *
 * Placeholders `{{key}}` are replaced with the HTML-escaped values passed to
 * render(). `{{assets}}` is always set to the URL of public/assets/ (usable
 * in page.html and page.css). `{{css}}` and `{{js}}` are reserved: page.css / page.js are inlined
 * there (inside the page's single <style> and <script> tag) and allowed by
 * sha256 hash in the CSP, so the policy needs neither 'unsafe-inline' nor
 * 'self' assets (which would break when base_path points at index.php).
 *
 * @see config/config.php → views
 */
final class View
{
    /**
     * Images, fonts and stylesheets may come from this site (public/, via
     * {{assets}}); nosniff stops an API response being loaded as CSS. Scripts
     * stay inline-by-hash only. Nothing loads from other origins.
     */
    private const BASE_CSP = [
        'default-src' => "'none'",
        'img-src' => "'self' data:",
        'font-src' => "'self'",
        'style-src' => "'self'",
        'form-action' => "'none'",
        'frame-ancestors' => "'none'",
        'base-uri' => "'none'",
    ];

    /** @var list<string> */
    private readonly array $paths;

    /** @param list<string> $paths extra view directories, searched first */
    public function __construct(array $paths = [])
    {
        $this->paths = [
            ...array_map(static fn (string $p): string => rtrim($p, '/\\'), $paths),
            dirname(__DIR__, 2) . '/resources/views',
        ];
    }

    /**
     * @param array<string, string|int|float|null> $vars  placeholder values (escaped)
     * @param array<string, string>                $csp   directives added to / overriding the
     *                                                    default policy, e.g. ['form-action' => "'self'"];
     *                                                    the page.css / page.js hashes are kept
     */
    public function render(Request $request, string $name, array $vars = [], array $csp = [], int $status = 200): Response
    {
        $dir = $this->locate($name);
        $css = self::read($dir . '/page.css');
        $js = self::read($dir . '/page.js');

        $vars['assets'] = $request->publicUrl('/assets');
        $replace = [];
        foreach ($vars as $key => $value) {
            if ($key === 'css' || $key === 'js') {
                throw new RuntimeException("View placeholder {{{$key}}} is reserved.");
            }
            $replace['{{' . $key . '}}'] = htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
        // {{assets}} also works inside page.css, e.g. url({{assets}}/bg.png).
        $css = strtr($css, ['{{assets}}' => $replace['{{assets}}']]);
        $replace['{{css}}'] = $css;
        $replace['{{js}}'] = $js;

        $html = strtr(self::read($dir . '/page.html'), $replace);

        // A caller's style-src / script-src replaces the default sources; the
        // hashes of the inlined page.css / page.js are added to it either way.
        $policy = array_merge(self::BASE_CSP, $csp);
        if ($css !== '') {
            $policy['style-src'] = ltrim(($policy['style-src'] ?? '') . ' ' . self::hash($css));
        }
        if ($js !== '') {
            $policy['script-src'] = ltrim(($policy['script-src'] ?? '') . ' ' . self::hash($js));
        }

        return new Response($html, $status, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Content-Security-Policy' => implode('; ', array_map(
                static fn (string $directive, string $value): string => $directive . ' ' . $value,
                array_keys($policy),
                $policy,
            )),
        ]);
    }

    /** The CSP source for an inline block, e.g. 'sha256-…'. */
    public static function hash(string $content): string
    {
        return "'sha256-" . base64_encode(hash('sha256', $content, true)) . "'";
    }

    /**
     * Read a view file the way the browser will see it. The HTML parser turns
     * CRLF and CR into LF before the CSP hash of an inline block is checked,
     * so a file saved with Windows line endings must be normalised first or
     * its hash never matches. A leading UTF-8 BOM is dropped too.
     */
    private static function read(string $file): string
    {
        $content = (string) @file_get_contents($file);
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }

        return str_replace(["\r\n", "\r"], "\n", $content);
    }

    private function locate(string $name): string
    {
        // Plain names only; no path traversal out of the view directories.
        if (preg_match('/^[a-z0-9][a-z0-9_-]*$/', $name) !== 1) {
            throw new RuntimeException("Invalid view name [$name].");
        }
        foreach ($this->paths as $path) {
            if (is_file($path . '/' . $name . '/page.html')) {
                return $path . '/' . $name;
            }
        }

        throw new RuntimeException("View [$name] not found in: " . implode(', ', $this->paths));
    }
}
