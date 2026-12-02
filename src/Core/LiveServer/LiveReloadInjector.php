<?php

declare(strict_types=1);

namespace Zara\Core\LiveServer;

/**
 * Injects the live reload JavaScript snippet just before </body>.
 *
 * The script connects to the dedicated SSE server and handles these events:
 *   - 'reload' + data 'css'  → reloads stylesheets only
 *   - 'reload' + data 'full' → reloads the entire page
 *   - 'ping'                 → ignored keepalive event
 */
final class LiveReloadInjector
{
    public function __construct(
        private readonly string $host,
        private readonly int    $ssePort,
    ) {}

    public function inject(string $html): string
    {
        if (!str_contains($html, '</body>')) {
            return $html;
        }

        return str_replace('</body>', $this->buildScript() . '</body>', $html);
    }

    private function buildScript(): string
    {
        $host = getenv('ZARA_LIVE_SERVER_HOST');
        $host = is_string($host) && $host !== '' ? $host : $this->host;

        $port = filter_var(
            getenv('ZARA_LIVE_SERVER_SSE_PORT'),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 65535]],
        );
        $port = $port === false ? $this->ssePort : $port;

        if (str_contains($host, ':') && !str_starts_with($host, '[')) {
            $host = '[' . $host . ']';
        }

        $url = sprintf('http://%s:%d', $host, $port);
        $urlLiteral = json_encode(
            $url,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR,
        );

        // Minimal JavaScript with no dependencies or bundler required.
        return <<<HTML
            <script>(function () {
                var es = new EventSource({$urlLiteral});

                es.addEventListener('reload', function (e) {
                    if (e.data === 'css') {
                        // Reload CSS without a page flash by adding a cache-busting
                        // parameter to each stylesheet.
                        document.querySelectorAll('link[rel="stylesheet"]').forEach(function (link) {
                            var u = new URL(link.href);
                            u.searchParams.set('_z', Date.now());
                            link.href = u.toString();
                        });
                    } else {
                        location.reload();
                    }
                });

                es.onerror = function () {
                    console.debug('[Zara] Live reload : reconnexion...');
              };

            console.debug('[Zara] Live reload connected to ' + {$urlLiteral});
        }());</script>
        HTML;
    }
}