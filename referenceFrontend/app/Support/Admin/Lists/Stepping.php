<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

use App\ApiClient\ListNeighbors;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;

/**
 * Stepping from a record's page to its neighbors in the list it was opened from (docs/design.md ADM-1,
 * R559): the page's query carries the list's address in one field ({@see ListAddress::FIELD}), which is
 * read only where it is the address of the record's own list, registered to step through
 * ({@see ListRegistry::steppable()}), and then by that list's reader, so a record's id is never sent to
 * the read of another list's neighbors. The list's read of neighbors is asked with the same filters and order,
 * and no page. The record's links carry the same address, so stepping keeps the view, since the view is
 * in the address. Given anything it cannot check, or where the read fails, there is no way to step and,
 * for an address it cannot check, nothing is called. Nothing is kept anywhere.
 */
final readonly class Stepping
{
    /**
     * @param  ListRegistry  $lists  The lists the screens registered.
     * @param  UrlGenerator  $urls  The site's routes.
     * @param  Container  $container  Makes the list's read of neighbors.
     */
    public function __construct(
        private ListRegistry $lists,
        private UrlGenerator $urls,
        private Container $container,
    ) {}

    /**
     * The way to step from a record, where its page was opened from a list.
     *
     * @param  Request  $request  The record page's request, with the list's address in its query.
     * @param  string  $listRoute  The named route of the record's own list, the only list whose address is read.
     * @param  string  $recordId  The record's id.
     * @param  string  $routeName  The named route of the record's page.
     * @param  string  $parameter  The route's parameter that takes the record's id.
     * @return ?Steps Null where there is no way to step.
     */
    public function steps(Request $request, string $listRoute, string $recordId, string $routeName, string $parameter): ?Steps
    {
        $from = $this->lists->steppable(FormInput::query($request, ListAddress::FIELD), $this->urls);
        if ($from === null || $from->list->routeName !== $listRoute || $from->list->neighbors === null) {
            return null;
        }
        $read = $this->container->make($from->list->neighbors);
        $neighbors = $read instanceof NeighborsRead ? $read->neighbors($recordId, $from->query) : null;
        if (! $neighbors instanceof ListNeighbors) {
            return null;
        }
        $link = fn (string $id): string => $this->urls->route($routeName, [$parameter => $id, ListAddress::FIELD => $from->address]);

        return new Steps(
            $from->address,
            $neighbors->previous === null ? null : $link($neighbors->previous->id),
            $neighbors->previous?->name,
            $neighbors->next === null ? null : $link($neighbors->next->id),
            $neighbors->next?->name,
            self::place($neighbors),
            $neighbors->inList,
        );
    }

    /**
     * Where the record stands, as "12 of 143", or "12 of more than 10,000" past the count's limit.
     *
     * @param  ListNeighbors  $neighbors  The read's answer.
     * @return ?string Null where the list answers no place or no total.
     */
    private static function place(ListNeighbors $neighbors): ?string
    {
        if ($neighbors->place === null || $neighbors->total === null) {
            return null;
        }

        return number_format($neighbors->place).' of '.($neighbors->totalIsMore ? 'more than ' : '').number_format($neighbors->total);
    }
}
