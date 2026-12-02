<?php

declare(strict_types=1);

namespace Zara\Studio\Http;

use Zara\Core\Http\HttpStatusCode;
use Zara\Core\Http\Interfaces\ResponseInterface;
use Zara\Core\Http\Response;

/** Serves the small, framework-owned JavaScript assets used by Studio pages. */
final class StudioAssetController
{
    public function confirmScript(): ResponseInterface
    {
        $path = dirname(__DIR__) . '/Resources/assets/studio-confirm.js';
        $script = file_get_contents($path);
        if ($script === false) {
            return new Response('', HttpStatusCode::NOT_FOUND);
        }

        return new Response($script, HttpStatusCode::OK, [
            'Content-Type' => 'text/javascript; charset=utf-8',
            'Cache-Control' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function sqlHighlightScript(): ResponseInterface
    {
        $path = dirname(__DIR__) . '/Resources/assets/studio-sql-highlight.js';
        $script = file_get_contents($path);
        if ($script === false) {
            return new Response('', HttpStatusCode::NOT_FOUND);
        }

        return new Response($script, HttpStatusCode::OK, [
            'Content-Type' => 'text/javascript; charset=utf-8',
            'Cache-Control' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function analyzerScript(): ResponseInterface
    {
        $path = dirname(__DIR__) . '/Resources/assets/studio-sql-analyzer.js';
        $script = file_get_contents($path);
        if ($script === false) {
            return new Response('', HttpStatusCode::NOT_FOUND);
        }

        return new Response($script, HttpStatusCode::OK, [
            'Content-Type' => 'text/javascript; charset=utf-8',
            'Cache-Control' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
