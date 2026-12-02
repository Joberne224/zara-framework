<?php

declare(strict_types=1);

namespace Zara\Core\LiveServer;

use Zara\Core\Http\Interfaces\MiddlewareInterface;
use Zara\Core\Http\Interfaces\RequestInterface;
use Zara\Core\Http\Interfaces\ResponseInterface;

/**
 * Intercepts HTML responses and injects the live reload script.
 *
 * Register this middleware only in development environments.
 */
final class LiveReloadMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly LiveReloadInjector $injector
    ) {}

    /**
     * Processes the request and injects the script when the response is HTML.
     */
    public function handle(RequestInterface $request, callable $next): ResponseInterface
    {
        $response = $next($request);

        if (
            getenv('ZARA_LIVE_SERVER') !== '1'
            || !$response instanceof ResponseInterface
            || !$this->isHtmlResponse($response)
        ) {
            return $response;
        }

        $injected = $this->injector->inject((string) $response->getBody());
        $hadContentLength = $response->getHeader('Content-Length') !== null;

        // Responses are immutable: withBody() drops the old Content-Length,
        // so restore it only when it was present.
        $response = $response->withBody($injected);

        return $hadContentLength
            ? $response->withHeader('Content-Length', (string) strlen($injected))
            : $response;
    }

    /**
     * Checks whether the response contains HTML content.
     */
    private function isHtmlResponse(ResponseInterface $response): bool
    {
        $contentType = $response->getHeader('Content-Type') ?? '';

        return str_contains($contentType, 'text/html');
    }
}
