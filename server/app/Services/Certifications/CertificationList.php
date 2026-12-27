<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Enums\Catalogue\Permission;
use App\Models\Certifications\Certification;
use App\Services\Documents\DocumentRepository;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The list of certifications as a caller is given it (CERT-1, PRM-5, ADM-1): one page of it,
 * and a certification's place in it, both read from one query ({@see query()}), which holds the list's
 * sight and its filters and nowhere else. A caller who holds `certifications.certification.view` for every
 * record is given every certification, those not deleted unless the deleted ones alone are asked; a caller whose roles are limited to areas or
 * programs is given those of their areas and every area inside them, and those their programs grant
 * or refresh ({@see CertificationLimits::getAuthorization()}), and nothing where their roles' powers are not live. Each
 * filter narrows that reach and never widens it.
 */
final readonly class CertificationList
{
    /**
     * @param  Certifications  $certifications  The certifications' query, by name and then by row key.
     * @param  CertificationLimits  $limits  What a limited caller reaches.
     * @param  CertificationSources  $sources  The condition of a certification that carries any permission.
     * @param  CursorPager  $pager  The page, and the neighbors.
     * @param  DocumentRepository  $documents  Whether the caller reads the document a list is kept to.
     */
    public function __construct(
        private Certifications $certifications,
        private CertificationLimits $limits,
        private CertificationSources $sources,
        private CursorPager $pager,
        private DocumentRepository $documents,
    ) {}

    /**
     * One page of the list as the caller is given it.
     *
     * @param  PageRequest  $page  The page.
     * @param  CertificationListFilters  $filters  The search and the filters.
     * @param  Caller  $caller  Who is asking.
     * @return Page<Certification>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(PageRequest $page, CertificationListFilters $filters, Caller $caller): Page|Refusal
    {
        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $this->query($filters, $caller);

        /** @var Page<Certification>|Refusal */
        return $this->pager->page($paged, $page);
    }

    /**
     * A certification's place in the list as {@see Page()} gives it to the caller, from the same query: the
     * certifications on either side, its place and the total. One the filters do not keep, or the caller's
     * reach does not hold, keeps its place by its area and its name and is not in the list.
     *
     * @param  CertificationListFilters  $filters  The search and the filters.
     * @param  Caller  $caller  Who is asking.
     * @param  Certification  $certification  The certification.
     * @return Neighbors<Certification>
     */
    public function neighbors(CertificationListFilters $filters, Caller $caller, Certification $certification): Neighbors
    {
        /** @var Builder<Model> $stepped The pager takes any model's query. */
        $stepped = $this->query($filters, $caller);

        // The list is ordered by its area first, so the row placed carries the area's sort columns too, on a copy.
        $placed = clone $certification;
        $placed->setAttribute('area_sort_name', $certification->area_id === null ? '' : ($certification->area->name ?? ''));
        $placed->setAttribute('area_sort_key', $certification->area_id ?? 0);

        /** @var Neighbors<Certification> */
        return $this->pager->neighbors($stepped, $placed);
    }

    /**
     * The list as the caller is given it: the certifications their reach holds, under the search and the
     * filters, grouped by area and by name within each ({@see Certifications::listQuery()}), so the order is total.
     *
     * @param  CertificationListFilters  $filters  The search and the filters.
     * @param  Caller  $caller  Who is asking.
     * @return Builder<Certification>
     */
    private function query(CertificationListFilters $filters, Caller $caller): Builder
    {
        $carries = $filters->carriesPermissions === null ? null : ($filters->carriesPermissions ? '' : 'NOT ').$this->sources->carriesCondition();

        return $this->certifications->listQuery(
            $this->limits->getAuthorization($caller, Permission::CertificationsCertificationView),
            $filters->requiredToEnter,
            $filters->words,
            $carries,
            $filters->retired,
            $this->documentKey($filters->documentId, $caller),
        );
    }

    /**
     * The row key of the document a list is kept to, where the caller reads it, as a certification's documents
     * are cut to the caller; 0, which names none, for a document of none or one the caller may not read, so
     * the list keeps nothing; null for a list kept to no document.
     *
     * @param  ?string  $documentId  The document's public id, as sent.
     * @param  Caller  $caller  Who is asking.
     */
    private function documentKey(?string $documentId, Caller $caller): ?int
    {
        if ($documentId === null) {
            return null;
        }
        $document = $this->documents->find($documentId);

        return $document === null || $this->documents->refusalToRead($caller, $document) !== null ? 0 : $document->id;
    }
}
