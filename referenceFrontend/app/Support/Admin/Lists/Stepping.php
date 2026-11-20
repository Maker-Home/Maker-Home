<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

use App\ApiClient\ApiClient;
use App\ApiClient\ListNeighbors;
use App\ApiClient\SearchGroup;
use App\Enums\SearchArea;
use App\Support\Admin\FormInput;
use App\Support\Search\SearchGroupAddress;
use App\Support\Search\TypedWords;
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
 *
 * A search is stepped through as a list is: where the address is the admin's page of the lines of the
 * record's own group ({@see SearchArea::steps()}), found from the record page's route, the page's query also
 * carries the result's place among the group's lines ({@see self::AT}), and the server's read of a
 * result's neighbors is asked with the words and that place. It answers no place, so none is drawn.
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
     * @param  ApiClient  $api  The API, for the read of a search result's neighbors.
     */
    public function __construct(
        private ListRegistry $lists,
        private UrlGenerator $urls,
        private Container $container,
        private ApiClient $api,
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
        $address = FormInput::query($request, ListAddress::FIELD);
        $search = $this->searchOf($address, $recordId, $routeName);
        if ($search !== null) {
            return $this->searchSteps($request, $search[0], $search[1], (string) $address, $recordId, $routeName, $parameter);
        }
        $from = $this->lists->steppable($address, $this->urls);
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
     * The way to step through a search's lines from one of its results: the server's read of the
     * result's neighbors, asked with the words and the place the record page's query carries. The
     * neighbors' links carry the same address, and the place before for Previous; for Next the place
     * after where the result is among the lines, and the same place where it is not, since the line now
     * at that place is the one after it.
     *
     * @param  Request  $request  The record page's request.
     * @param  SearchGroup  $group  The record's group.
     * @param  TypedWords  $words  The words the address carries.
     * @param  string  $address  The address, the way back.
     * @param  string  $recordId  The record's id.
     * @param  string  $routeName  The named route of the record's page.
     * @param  string  $parameter  The route's parameter that takes the record's id.
     * @return ?Steps Null where the place is not one the server reads, or the read fails.
     */
    private function searchSteps(Request $request, SearchGroup $group, TypedWords $words, string $address, string $recordId, string $routeName, string $parameter): ?Steps
    {
        $at = FormInput::query($request, self::AT);
        if ($at === null || preg_match('/^[1-9]\d{0,2}$/', $at) !== 1 || (int) $at > self::DEEPEST) {
            return null;
        }
        $at = (int) $at;
        $neighbors = $this->api->readSearchNeighbors($group, $recordId, $words->text, $at);
        if (! $neighbors instanceof ListNeighbors) {
            return null;
        }
        $link = fn (string $id, int $place): string => $this->urls->route($routeName, [
            $parameter => $id,
            ListAddress::FIELD => $address,
            self::AT => max(1, min(self::DEEPEST, $place)),
        ]);

        return new Steps(
            $address,
            $neighbors->previous === null ? null : $link($neighbors->previous->id, $at - 1),
            $neighbors->previous?->name,
            $neighbors->next === null ? null : $link($neighbors->next->id, $neighbors->inList ? $at + 1 : $at),
            $neighbors->next?->name,
            null,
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
