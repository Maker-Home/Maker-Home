<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

use Illuminate\Http\Request;
use Illuminate\Routing\Router;

/**
 * The admin lists the screens registered, one for the application (docs/design.md ADM-1): a screen adds
 * its list's declaration in its own service provider, as it adds its menu entry. A list is kept by its
 * route's name and its operation, since one page may hold more than one list, as an item's page holds its
 * units and the people who hold it, and is named by both ({@see named()}). A record's page reads the address
 * it was given as the address of its own list, by both, and only where that list is registered to step
 * through ({@see steppable()}). A form of a list's bar finds the lists of its address here too, a list on a
 * record's page among them ({@see allAt()}): one route holds one list with a report at most, so a saved
 * view's form finds its list among them by its report.
 */
final class ListRegistry
{
    /** @var array<string, array<string, ListDeclaration>> Each list, by its route's name and then by its operation. */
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
     * @throws \LogicException Where a parameter of its route names no filter of it set elsewhere, where its route
     *                         holds a list of its operation already, or where its route holds another list with
     *                         a report and it has one too, each a fault of the code.
     */
    public function add(ListDeclaration $list): void
    {
        foreach ($list->routeParameters as $parameter) {
            $filter = $list->filterOf($parameter);
            if ($filter === null || ! $filter->elsewhere || $filter->field !== $parameter) {
                throw new \LogicException('The list of the route '.$list->routeName.' names no filter set elsewhere for its parameter '.$parameter.'.');
            }
        }
        $there = $this->lists[$list->routeName] ?? [];
        if (isset($there[$list->operation])) {
            throw new \LogicException('The route '.$list->routeName.' holds a list of '.$list->operation.' already.');
        }
        foreach ($there as $other) {
            if ($list->report !== null && $other->report !== null) {
                throw new \LogicException('The route '.$list->routeName.' holds a list with a report already, '.$other->operation.'.');
            }
        }
        $this->lists[$list->routeName][$list->operation] = $list;
    }

    /**
     * A list by its route's name and its operation.
     *
     * @param  string  $routeName  The named route of the list's page.
     * @param  string  $operation  The operation that answers the list.
     *
     * @throws \LogicException Where no screen registered it, which is a fault of the code.
     */
    public function named(string $routeName, string $operation): ListDeclaration
    {
        return $this->lists[$routeName][$operation] ?? throw new \LogicException('No list of '.$operation.' is registered for the route '.$routeName.'.');
    }

    /**
     * The address read as the address of one list, by its route's name and its operation, where it is that list's
     * and the list is registered with a read of its neighbors ({@see at()}).
     *
     * @param  ?string  $address  The text a record's page was given, which nothing trusts.
     * @param  string  $routeName  The named route of the list's page.
     * @param  string  $operation  The operation that answers the list.
     * @return ?ListAddress Null for anything else.
     */
    public function steppable(?string $address, string $routeName, string $operation): ?ListAddress
    {
        $read = $this->at($address, $routeName, $operation);

        return $read !== null && $read->list->neighbors !== null ? $read : null;
    }

    /**
     * The address read as the address of one registered list, by its route's name and its operation, where the
     * address is a page of that list's route ({@see allAt()}).
     *
     * @param  ?string  $address  The text a page was given, which nothing trusts.
     * @param  string  $routeName  The named route of the list's page.
     * @param  string  $operation  The operation that answers the list.
     * @return ?ListAddress Null for anything else.
     */
    public function at(?string $address, string $routeName, string $operation): ?ListAddress
    {
        foreach ($this->allAt($address) as $read) {
            if ($read->list->routeName === $routeName && $read->list->operation === $operation) {
                return $read;
            }
        }

        return null;
    }

    /**
     * Every registered list an address names, each read: a path with no scheme and no host, of at most
     * {@see ListAddress::LENGTH} characters, that the named route of a registered list matches, each parameter
     * held to the route's own pattern. Its query is then read by each list's reader, with the route's
     * parameters as the path holds them. A form of a list's bar carries its address so, and a record's page is
     * given it so. Most routes hold one list.
     *
     * @param  ?string  $address  The text a page or a form was given, which nothing trusts.
     * @return list<ListAddress> None for anything else.
     */
    public function allAt(?string $address): array
    {
        $parts = ListAddress::parts($address);
        if ($address === null || $parts === null) {
            return [];
        }
        $request = Request::create($parts['path'] ?? '', 'GET');
        $routes = $this->router->getRoutes();
        foreach ($this->lists as $routeName => $lists) {
            $route = $routes->getByName($routeName);
            if ($route === null || ! $route->matches($request, false)) {
                continue;
            }
            $bound = (clone $route)->bind($request)->parameters();
            parse_str($parts['query'] ?? '', $query);
            $read = [];
            foreach ($lists as $list) {
                $parameters = [];
                foreach ($bound as $name => $value) {
                    if (in_array($name, $list->routeParameters, true) && is_string($value)) {
                        $parameters[$name] = $value;
                    }
                }
                $read[] = new ListAddress($list, ListReader::read($list, $query, $parameters), $address, $parameters);
            }

            return $read;
        }

        return [];
    }
}
