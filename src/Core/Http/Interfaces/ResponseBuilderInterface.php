<?php

namespace Zara\Core\Http\Interfaces;

use Zara\Core\Routing\Interfaces\RouteMatchInterface;

interface ResponseBuilderInterface
{
    public function handle(RouteMatchInterface $routeMatch, array $params): ResponseInterface;
}