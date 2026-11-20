<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

use Illuminate\Http\Request;
use Illuminate\Routing\Router;

/**
 * The admin lists the screens registered, one for the application (docs/design.md ADM-1): a screen adds
 * its list's declaration in its own service provider, as it adds its menu entry. A record's page finds
 * here the list whose address it was given, and reads that address only where it is the address of a
 * list registered to step through ({@see steppable()}). A form of a list's bar finds its list here too,
 * a list on a record's page among them ({@see at()}).
 */
final class ListRegistry
{
    /** @var array<string, ListDeclaration> Each list, by its route's name. */
    private array $lists = [];

    /**
     * @param  Router  $router  The site's routes, against whose patterns an address's path is matched.
     */
    public function __construct(private readonly Router $router) {}

    /**
     * Register a list.
     *
     * @param  ListDeclaration  $list  The list's declaration.
     *
     * @throws \LogicException Where a parameter of its route names no filter of it set elsewhere, which is a fault of the code.
     */
    public function add(ListDeclaration $list): void
    {
        foreach ($list->routeParameters as $parameter) {
            $filter = $list->filterOf($parameter);
            if ($filter === null || ! $filter->elsewhere || $filter->field !== $parameter) {
                throw new \LogicException('The list of the route '.$list->routeName.' names no filter set elsewhere for its parameter '.$parameter.'.');
            }
        }
        $this->lists[$list->routeName] = $list;
    }

    /**
     * A list by its route's name.
     *
     * @param  string  $routeName  The named route of the list's page.
     *
     * @throws \LogicException Where no screen registered it, which is a fault of the code.
     */
    public function named(string $routeName): ListDeclaration
    {
        return $this->lists[$routeName] ?? throw new \LogicException('No list is registered for the route '.$routeName.'.');
    }

    /**
     * The list an address names, read, where the address is one of this site's lists to step through: a
     * list registered with a read of its neighbors ({@see at()}).
     *
     * @param  ?string  $address  The text a record's page was given, which nothing trusts.
     * @return ?ListAddress Null for anything else.
     */
    public function steppable(?string $address): ?ListAddress
    {
        $read = $this->at($address);

        return $read !== null && $read->list->neighbors !== null ? $read : null;
    }

    /**
     * The list an address names, read, where the address is one of this site's registered lists: a path
     * with no scheme and no host, of at most {@see ListAddress::LENGTH} characters, that the named route of
     * a registered list matches, each parameter held to the route's own pattern. Its query is then read by
     * that list's reader, with the route's parameters as the path holds them. A form of the list's bar
     * carries its address so, and a record's page is given it so.
     *
     * @param  ?string  $address  The text a page or a form was given, which nothing trusts.
     * @return ?ListAddress Null for anything else.
     */
    public function at(?string $address): ?ListAddress
    {
        $parts = ListAddress::parts($address);
        if ($address === null || $parts === null) {
            return null;
        }
        $request = Request::create($parts['path'] ?? '', 'GET');
        $routes = $this->router->getRoutes();
        foreach ($this->lists as $list) {
            $route = $routes->getByName($list->routeName);
            if ($route === null || ! $route->matches($request, false)) {
                continue;
            }
            $parameters = [];
            foreach ((clone $route)->bind($request)->parameters() as $name => $value) {
                if (in_array($name, $list->routeParameters, true) && is_string($value)) {
                    $parameters[$name] = $value;
                }
            }
            parse_str($parts['query'] ?? '', $query);

            return new ListAddress($list, ListReader::read($list, $query, $parameters), $address, $parameters);
        }

        return null;
    }
}
