<?php

declare(strict_types=1);

namespace App\Support\Api;

use Illuminate\Container\Container;
use Illuminate\Routing\ControllerDispatcher;
use Illuminate\Routing\Route;

/**
 * Laravel's controller dispatcher, with an operation's return value handed to the {@see ResponseWriter}.
 * Every other controller, such as a sign-in page's, is dispatched as Laravel does.
 */
final class ApiControllerDispatcher extends ControllerDispatcher
{
    /**
     * @param  Container  $container  Laravel's container, which resolves a controller's parameters.
     * @param  OperationDeclarations  $operations  Says whether a route is an operation.
     * @param  ResponseWriter  $writer  Writes an operation's answer.
     */
    public function __construct(
        Container $container,
        private readonly OperationDeclarations $operations,
        private readonly ResponseWriter $writer,
    ) {
        parent::__construct($container);
    }

    /**
     * Run the controller.
     *
     * @param  Route  $route  The route.
     * @param  object  $controller  The controller instance.
     * @param  string  $method  The method to call.
     */
    #[\Override]
    public function dispatch(Route $route, mixed $controller, mixed $method): mixed
    {
        $result = parent::dispatch($route, $controller, $method);

        return $this->operations->isOperation($route) ? new OperationResult($result, $this->writer) : $result;
    }
}
