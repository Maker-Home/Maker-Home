<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;

/**
 * The read of a record's neighbors that {@see Stepping::ask()} added to the request's pool, with what
 * drawing the way to step from its answer needs ({@see Stepping::drawn()}).
 */
final readonly class AskedSteps
{
    /**
     * @param  PendingCall<ListNeighbors>  $neighbors  The read of the record's neighbors.
     * @param  string  $address  The address of the list or the search, the way back, which each link carries.
     * @param  string  $routeName  The named route of the record's page.
     * @param  string  $parameter  The route's parameter that takes the record's id.
     * @param  ?int  $at  The result's place among a search group's lines, from 1; null for a list.
     * @param  array<string, string>  $parameters  The route's other parameters, given as they are to every link.
     */
    public function __construct(
        public PendingCall $neighbors,
        public string $address,
        public string $routeName,
        public string $parameter,
        public ?int $at,
        public array $parameters = [],
    ) {}
}
