<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Certifications;

use App\Http\Requests\Certifications\ReadCertificationNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\Certifications\Certification;
use App\Services\Certifications\CertificationList;
use App\Support\Api\Caller;

/**
 * Read where a certification stands in the list of certifications (docs/design.md ADM-1, CERT-1, PRM-5): the
 * certifications before and after it under the list's own search and filters, by name, its place and the
 * total, so that a certification's page can step through the list it was opened from. Each neighbor is named
 * by its name, as the list's row names it. The list is worked out afresh and nothing is kept.
 *
 * It is read as the list is, under the list's permission, from the one query both call
 * ({@see CertificationList::neighbors()}), which holds the list's sight: a certification a caller whose role
 * is limited to an area or a program does not reach is never a neighbor and never counted. The certification
 * the path names is refused as reading it refuses it, before anything of the list is read, and as an id that
 * names nothing is. One the filters do not keep now holds its place.
 */
final readonly class ReadCertificationNeighbors
{
    /**
     * @param  CertificationList  $list  The list as the caller is given it.
     */
    public function __construct(
        private CertificationList $list,
    ) {}

    /**
     * The certification's place.
     *
     * @param  ReadCertificationNeighborsRequest  $request  The list's search and filters.
     * @param  Certification  $certificationId  The certification the path named.
     */
    public function __invoke(ReadCertificationNeighborsRequest $request, Certification $certificationId): ListNeighbors
    {
        $neighbors = $this->list->neighbors($request->listFilters(), Caller::of($request), $certificationId);

        return ListNeighbors::of($neighbors->map(static fn (Certification $neighbor): ListNeighbor => new ListNeighbor($neighbor->publicId(), $neighbor->name)));
    }
}
