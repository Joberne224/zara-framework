<?php

declare(strict_types=1);

namespace Zara\Core\Media;

use Zara\Container\Container;
use Zara\Core\Http\Middleware\AuthMiddleware;
use Zara\Core\Routing\Interfaces\RouterInterface;

final class MediaModule
{
    public static function register(Container $container, MediaStorageConfig $config): void
    {
        $container->set(MediaStorageConfig::class, $config);

        foreach ([
            MediaRepository::class,
            MediaThumbnailer::class,
            MediaLibrary::class,
            MediaAccessController::class,
        ] as $service) {
            $container->define($service, [
                'callable' => $service,
                'scope' => 'singleton',
                'public' => true,
            ]);
        }

        $router = $container->get(RouterInterface::class);
        $handlers = [
            MediaAccessController::class . '::show' => false,
            MediaAccessController::class . '::thumbnail' => false,
        ];
        foreach ($router->getRoutes() as $route) {
            $handler = (string) $route['handler'];
            if (array_key_exists($handler, $handlers)) {
                $handlers[$handler] = true;
            }
        }
        if (!in_array(false, $handlers, true)) {
            return;
        }

        $router->group(
            ['middlewares' => [AuthMiddleware::class]],
            static function (RouterInterface $router) use ($handlers): void {
                if (!$handlers[MediaAccessController::class . '::show']) {
                    $router->get('/media/{id}', [MediaAccessController::class, 'show'])
                        ->name('media.show');
                }
                if (!$handlers[MediaAccessController::class . '::thumbnail']) {
                    $router->get('/media/{id}/thumbnail', [MediaAccessController::class, 'thumbnail'])
                        ->name('media.thumbnail');
                }
            },
        );
    }
}
