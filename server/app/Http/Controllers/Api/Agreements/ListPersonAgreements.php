<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Agreements;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Agreements\AgreementSignature;
use App\Http\Resources\Agreements\PersonAgreement;
use App\Http\Resources\Agreements\PersonAgreementList;
use App\Models\People\Person;
use App\Services\Agreements\AgreementBook;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Memberships\MembershipDays;
use App\Support\Refusal;

/**
 * List where a person stands in each agreement (docs/design.md AGR-2, AGR-3, AGR-8, POR-9, ADM-2): whether
 * they are current now, the version they would sign, and each of their signatures with the version it
 * signed, by the agreements' keys. The person, a guardian of a child, and an admin who may view agreements
 * read it; a person the caller may not see is not found.
 */
final readonly class ListPersonAgreements
{
    /**
     * @param  AgreementBook  $book  The agreements.
     * @param  AgreementSignatures  $signatures  Where the person stands in each.
     * @param  MembershipDays  $days  The time now.
     */
    public function __construct(
        private AgreementBook $book,
        private AgreementSignatures $signatures,
        private MembershipDays $days,
    ) {}

    /**
     * One page of the person's agreements.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path names.
     * @return PersonAgreementList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): PersonAgreementList|Refusal
    {
        $page = $this->book->page($request->page());
        if ($page instanceof Refusal) {
            return $page;
        }
        $states = $this->signatures->statesOf($personId, $page->items, $this->days->now());
        $signed = [];
        foreach ($states as $state) {
            $signed = [...$signed, ...$state->signatures];
        }
        $people = $this->signatures->peopleNamedBy($signed);
        $items = [];
        foreach ($states as $state) {
            $signatures = [];
            foreach ($state->signatures as $signature) {
                $signatures[] = AgreementSignature::of($signature, $state->agreement->key, $state->versionNumbers[$signature->agreement_version_id], $people);
            }
            $items[] = new PersonAgreement($personId->publicId(), $state->agreement->key, $state->agreement->name, $state->currentVersion->number, $state->current, $signatures);
        }

        return new PersonAgreementList($items, $page->nextCursor);
    }
}
