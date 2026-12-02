<?php

declare(strict_types=1);

namespace Zara\Studio\Http;

use Zara\Core\Http\HttpStatusCode;
use Zara\Core\Http\Interfaces\ResponseInterface;
use Zara\Core\Routing\Interfaces\RouterInterface;
use Zara\Studio\Navigation\StudioMenuRegistry;
use Zara\View\Interfaces\ViewInterface;

/** Adds the shared Studio navigation tree to every authenticated Studio view. */
final class StudioView implements ViewInterface
{
    public function __construct(
        private readonly ViewInterface $inner,
        private readonly StudioMenuRegistry $menu,
        private readonly StudioGate $gate,
        private readonly RouterInterface $router,
    ) {
    }

    public function render(string $template, array $data = [], int $statusCode = HttpStatusCode::OK): ResponseInterface
    {
        $data['studioConfirmScriptUrl'] = $this->router->route('studio.assets.confirm');
        $data['studioSqlHighlightScriptUrl'] = $this->router->route('studio.assets.sql-highlight');
        $data['studioSqlAnalyzerScriptUrl'] = $this->router->route('studio.assets.sql-analyzer');
        if (($data['signedIn'] ?? false) === true) {
            $activePage = is_string($data['activePage'] ?? null) ? $data['activePage'] : '';
            $data['studioMenu'] = $this->menu->navigation($activePage, $this->gate->permissions());
        }
        return $this->inner->render($template, $data, $statusCode);
    }
}
