<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

use App\ApiClient\ApiPool;
use App\ApiClient\ListNeighbor;
use App\ApiClient\ListNeighbors;
use App\ApiClient\SearchGroup;
use App\Enums\SearchArea;
use App\Support\Admin\FormInput;
use App\Support\Search\SearchGroupAddress;
use App\Support\Search\TypedWords;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;

/**
 * Stepping from a record's page to its neighbors in the list it was opened from (docs/design.md ADM-1,
 * R559): the page's query carries the list's address in one field ({@see ListAddress::FIELD}), which is
 * read only where it is the address of the record's own list, named by its route and its operation, since a
 * page may hold more than one list, and registered to step through ({@see ListRegistry::steppable()}), and then
 * by that list's reader, so a record's id is never sent to the read of another list's neighbors. The list's
 * read of neighbors is asked with the same filters and order, and no page. The record's links carry the same address, so stepping keeps the view, since the view is
 * in the address. Given anything it cannot check, or where the read fails, there is no way to step and,
 * for an address it cannot check, nothing is called. Nothing is kept anywhere.
 *
 * A search is stepped through as a list is: where the address is the admin's page of the lines of the
 * record's own group ({@see SearchArea::steps()}), found from the record page's route, the page's query also
 * carries the result's place among the group's lines ({@see self::AT}), and the server's read of a
 * result's neighbors is asked with the words and that place. It answers no place, so none is drawn.
 *
 * A page that reads several things at once asks for the neighbors with the round after its record is
 * given ({@see self::ask()}), so nothing about a record is read before the record itself, and draws the
 * way to step from that call ({@see self::drawn()}); {@see self::steps()} asks and draws at once.
 *
 * A record whose page's path names more than the record, as a change request's names its class, gives the
 * route's other parameters, fixed for every neighbor, since every neighbor of its list shares them.
 *
 * A neighbor whose id the record page's route would not take, by the route's own constraint on the
 * parameter, is not offered: there is no Previous or no Next for it.
 */
final readonly class Stepping
{
    /** The field of a record's page opened from a search that carries the result's place among its group's lines, from 1. */
    public const string AT = 'at';

    /** The deepest place among a group's lines that the server reads the neighbors of. */
    public const int DEEPEST = 250;

    /**
     * @param  ListRegistry  $lists  The lists the screens registered.
     * @param  UrlGenerator  $urls  The site's routes.
     * @param  Container  $container  Makes the list's read of neighbors.
     * @param  ApiPool  $pool  The request's reads sent together, for the read of a search result's neighbors.
     * @param  Router  $router  The site's routes, whose constraints a neighbor's id is held to.
     */
    public function __construct(
        private ListRegistry $lists,
        private UrlGenerator $urls,
        private Container $container,
        private ApiPool $pool,
        private Router $router,
    ) {}

    /**
     * The way to step from a record, where its page was opened from a list: asked and drawn at once.
     *
     * @param  Request  $request  The record page's request, with the list's address in its query.
     * @param  string  $listRoute  The named route of the record's own list, the only list whose address is read.
     * @param  string  $listOperation  The operation that answers that list, which names it among the lists of its route.
     * @param  string  $recordId  The record's id.
     * @param  string  $routeName  The named route of the record's page.
     * @param  string  $parameter  The route's parameter that takes the record's id.
     * @param  array<string, string>  $parameters  The route's other parameters, given as they are to every link, where its path names more than the record.
     * @return ?Steps Null where there is no way to step.
     */
    public function steps(Request $request, string $listRoute, string $listOperation, string $recordId, string $routeName, string $parameter, array $parameters = []): ?Steps
    {
        return $this->drawn($this->ask($request, $listRoute, $listOperation, $recordId, $routeName, $parameter, $parameters));
    }

    /**
     * Ask, in the request's pool, for the record's neighbors in the list or the search its page was
     * opened from. It sends nothing.
     *
     * @param  Request  $request  The record page's request, with the list's address in its query.
     * @param  string  $listRoute  The named route of the record's own list, the only list whose address is read.
     * @param  string  $listOperation  The operation that answers that list, which names it among the lists of its route.
     * @param  string  $recordId  The record's id.
     * @param  string  $routeName  The named route of the record's page.
     * @param  string  $parameter  The route's parameter that takes the record's id.
     * @param  array<string, string>  $parameters  The route's other parameters, given as they are to every link, where its path names more than the record.
     * @return ?AskedSteps Null where there is no way to step, and nothing was asked.
     */
    public function ask(Request $request, string $listRoute, string $listOperation, string $recordId, string $routeName, string $parameter, array $parameters = []): ?AskedSteps
    {
        $address = FormInput::query($request, ListAddress::FIELD);
        $search = $this->searchOf($address, $recordId, $routeName);
        if ($search !== null) {
            $at = FormInput::query($request, self::AT);
            if ($at === null || preg_match('/^[1-9]\d{0,2}$/', $at) !== 1 || (int) $at > self::DEEPEST) {
                return null;
            }

            return new AskedSteps($this->pool->readSearchNeighbors($search[0], $recordId, $search[1]->text, (int) $at), (string) $address, $routeName, $parameter, (int) $at, $parameters);
        }
        $from = $this->lists->steppable($address, $listRoute, $listOperation);
        if ($from === null || $from->list->neighbors === null) {
            return null;
        }
        $read = $this->container->make($from->list->neighbors);
        $asked = $read instanceof NeighborsRead ? $read->askNeighbors($recordId, $from->query) : null;

        return $asked === null ? null : new AskedSteps($asked, $from->address, $routeName, $parameter, null, $parameters);
    }

    /**
     * The way to step from a record, from the neighbors asked for it.
     *
     * @param  ?AskedSteps  $asked  What {@see self::ask()} asked; null where it asked nothing.
     * @return ?Steps Null where there is no way to step, or the read failed.
     */
    public function drawn(?AskedSteps $asked): ?Steps
    {
        $neighbors = $asked?->neighbors->answer();
        if ($asked === null || ! $neighbors instanceof ListNeighbors) {
            return null;
        }

        return $asked->at === null ? $this->listSteps($asked, $neighbors) : $this->searchSteps($asked, $neighbors, $asked->at);
    }

    /**
     * The way to step through a list from one of its records: the neighbors' links carry the same address.
     *
     * @param  AskedSteps  $asked  What was asked.
     * @param  ListNeighbors  $neighbors  The list's read of the record's neighbors.
     */
    private function listSteps(AskedSteps $asked, ListNeighbors $neighbors): Steps
    {
        $link = fn (string $id): string => $this->urls->route($asked->routeName, [...$asked->parameters, $asked->parameter => $id, ListAddress::FIELD => $asked->address]);
        $previous = $this->taken($asked, $neighbors->previous);
        $next = $this->taken($asked, $neighbors->next);

        return new Steps(
            $asked->address,
            $previous === null ? null : $link($previous->id),
            $previous?->name,
            $next === null ? null : $link($next->id),
            $next?->name,
            self::place($neighbors),
            $neighbors->inList,
        );
    }

    /**
     * The group and the words of an address that is the admin's page of the lines of the record's own
     * group, where that group steps: checked as a list's address is ({@see ListAddress::parts()}), with
     * words enough to search for.
     *
     * @param  ?string  $address  The address the record's page was given, which nothing trusts.
     * @param  string  $recordId  The record's id.
     * @param  string  $routeName  The named route of the record's page.
     * @return ?array{0: SearchGroup, 1: TypedWords} Null for anything else.
     */
    private function searchOf(?string $address, string $recordId, string $routeName): ?array
    {
        $parts = ListAddress::parts($address);
        if ($parts === null) {
            return null;
        }
        $area = SearchArea::Admin;
        foreach (SearchGroup::cases() as $group) {
            if (! $area->steps($group) || ($area->lineRoute($group, $recordId)[0] ?? null) !== $routeName
                || ($parts['path'] ?? '') !== $this->urls->route($area->groupRoute(), ['searchGroupKey' => SearchGroupAddress::of($group)], false)) {
                continue;
            }
            parse_str($parts['query'] ?? '', $query);
            $words = is_string($query[TypedWords::FIELD] ?? null) ? new TypedWords(trim($query[TypedWords::FIELD])) : null;

            return $words !== null && $words->askable() ? [$group, $words] : null;
        }

        return null;
    }

    /**
     * The way to step through a search's lines from one of its results, from the server's read of the
     * result's neighbors, asked with the words and the place the record page's query carries. The
     * neighbors' links carry the same address, and the place before for Previous; for Next the place
     * after where the result is among the lines, and the same place where it is not, since the line now
     * at that place is the one after it.
     *
     * @param  AskedSteps  $asked  What was asked.
     * @param  ListNeighbors  $neighbors  The server's read of the result's neighbors.
     * @param  int  $at  The result's place among the group's lines, from 1.
     */
    private function searchSteps(AskedSteps $asked, ListNeighbors $neighbors, int $at): Steps
    {
        $link = fn (string $id, int $place): string => $this->urls->route($asked->routeName, [
            ...$asked->parameters,
            $asked->parameter => $id,
            ListAddress::FIELD => $asked->address,
            self::AT => max(1, min(self::DEEPEST, $place)),
        ]);
        $previous = $this->taken($asked, $neighbors->previous);
        $next = $this->taken($asked, $neighbors->next);

        return new Steps(
            $asked->address,
            $previous === null ? null : $link($previous->id, $at - 1),
            $previous?->name,
            $next === null ? null : $link($next->id, $neighbors->inList ? $at + 1 : $at),
            $next?->name,
            null,
            $neighbors->inList,
        );
    }

    /**
     * A neighbor whose id the record page's route takes, by the route's own constraint on its parameter.
     *
     * @param  AskedSteps  $asked  What was asked, naming the route and its parameter.
     * @param  ?ListNeighbor  $neighbor  The neighbor the server gave; null for none.
     * @return ?ListNeighbor Null for none, and for an id the route would not take.
     */
    private function taken(AskedSteps $asked, ?ListNeighbor $neighbor): ?ListNeighbor
    {
        $constraint = $this->router->getRoutes()->getByName($asked->routeName)?->wheres[$asked->parameter] ?? null;
        if ($neighbor === null || ! is_string($constraint)) {
            return $neighbor;
        }

        return preg_match('#^(?:'.$constraint.')$#Du', $neighbor->id) === 1 ? $neighbor : null;
    }

    /**
     * Where the record stands, as "12 of 143", or "12 of more than 10,000" past the count's limit.
     *
     * @param  ListNeighbors  $neighbors  The read's answer.
     * @return ?string Null where the list answers no place or no total.
     */
    private static function place(ListNeighbors $neighbors): ?string
    {
        if ($neighbors->place === null || $neighbors->totalSize === null) {
            return null;
        }

        return number_format($neighbors->place).' of '.($neighbors->totalSizeIsMore ? 'more than ' : '').number_format($neighbors->totalSize);
    }
}
