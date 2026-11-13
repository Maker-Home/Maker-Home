<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;

/**
 * A route collection that keeps every route added to it, a second one at the same method and path
 * included, where Laravel's own keeps only the last.
 */
final class RecordingRouteCollection extends RouteCollection
{
    /** @var list<Route> Every route added, in order. */
    public array $added = [];

    /**
     * Keep the route, then add it as Laravel does.
     *
     * @param  Route  $route  The route.
     */
    #[\Override]
    public function add(Route $route): Route
    {
        $this->added[] = $route;

        return parent::add($route);
    }
}
