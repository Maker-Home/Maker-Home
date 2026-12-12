<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Closures;

use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\Closures\Closure;
use App\Services\Closures\ClosureRepository;

/**
 * Read where a closure stands in the list of closures (docs/design.md ADM-1, EVT-27): the closures before and
 * after it in the list's own order, the newest first, its place and the total, so that a closure's page can
 * step through the list. The list takes no filter and shows every caller who may read it every closure,
 * lifted and ended ones included, so the read takes no field and is read as the list is, under its
 * permission, from the one query both call ({@see ClosureRepository::neighbors()}). Each neighbor is named by its
 * reason, as the list's row gives it. The list is worked out afresh and nothing is kept.
 */
final readonly class ReadClosureNeighbors
{
    /**
     * @param  ClosureRepository  $closures  The list.
     */
    public function __construct(private ClosureRepository $closures) {}

    /**
     * The closure's place.
     *
     * @param  Closure  $closureId  The closure the path named.
     */
    public function __invoke(Closure $closureId): ListNeighbors
    {
        $neighbors = $this->closures->neighbors($closureId);

        return ListNeighbors::of($neighbors->map(static fn (Closure $closure): ListNeighbor => new ListNeighbor($closure->publicId(), $closure->reason)));
    }
}
