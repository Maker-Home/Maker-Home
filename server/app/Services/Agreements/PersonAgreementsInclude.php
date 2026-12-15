<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\People\PersonInclude;
use App\Http\Resources\Agreements\AgreementSignature;
use App\Http\Resources\Agreements\PersonAgreement;
use App\Http\Resources\Agreements\PersonAgreementList;
use App\Models\Agreements\AgreementSignature as AgreementSignatureRecord;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Support\Agreements\PersonAgreementState;
use App\Support\Api\Caller;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * Where a person stands in each agreement, as an include of their read (docs/design.md API-25, R577,
 * AGR-2, AGR-3, AGR-8): the first page of the list of their agreements, by the agreements' keys, fifty to
 * a page, which is the list's own default page. No rule caps the agreements, and the statements do not grow with them.
 * listPersonAgreements goes on from it. Both build their page here, so a page and its cursor are the
 * same wherever they are read.
 */
final readonly class PersonAgreementsInclude implements RecordInclude
{
    /**
     * @param  AgreementDocuments  $repository  The agreements.
     * @param  AgreementSignatures  $signatures  Where the person stands in each.
     * @param  MembershipDays  $days  The time now.
     * @param  SignatureScans  $scans  Which signatures have their scan kept.
     * @param  AskedAgreements  $asked  Which agreements are asked of the person.
     */
    public function __construct(
        private AgreementDocuments $repository,
        private AgreementSignatures $signatures,
        private MembershipDays $days,
        private SignatureScans $scans,
        private AskedAgreements $asked,
    ) {}

    /**
     * One page of where the person stands in each agreement, by the title each stands at: every agreement
     * not retired that is asked of them (AGR-4), and each other one the person has a signature of.
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page asked for.
     * @return PersonAgreementList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Person $person, PageRequest $page): PersonAgreementList|Refusal
    {
        $now = $this->days->now();
        $asked = $this->asked->inUseAskedOf($person, $now);
        $agreements = $this->repository->pageFor($person, $page, $asked);
        if ($agreements instanceof Refusal) {
            return $agreements;
        }
        $states = $this->signatures->statesOf($person, $agreements->items, $now, $asked);
        $rows = $this->signatureRows($states);
        $items = [];
        foreach ($states as $index => $state) {
            $items[] = new PersonAgreement($person->publicId(), $state->agreement->publicId(), $state->currentVersion->title, $state->currentVersion->number, $state->asked, $state->current, $state->stillToSign, $state->signers, $state->signAgainBy, $rows[$index]);
        }

        return new PersonAgreementList($items, $agreements->nextCursor, $agreements->previousCursor, $agreements->totalSize, $agreements->totalSizeIsMore);
    }

    /**
     * One signature as the list of the person's agreements gives it among their agreement's signatures, the
     * record it is named by where it has no read of one (docs/design.md API-26); null where its person or its
     * agreement is no longer on file, or the list no longer shows it.
     *
     * @param  AgreementSignatureRecord  $signature  The signature.
     */
    public function signature(AgreementSignatureRecord $signature): ?AgreementSignature
    {
        $person = Person::query()->find($signature->person_id);
        $documentKey = DocumentVersion::query()->whereKey($signature->document_version_id)->value('document_id');
        $agreement = $documentKey === null ? null : Document::query()->find($documentKey);
        if (! $person instanceof Person || ! $agreement instanceof Document) {
            return null;
        }
        $states = $this->signatures->statesOf($person, [$agreement], $this->days->now());
        foreach ($this->signatureRows($states) as $rows) {
            foreach ($rows as $row) {
                if ($row->id->value === $signature->public_id) {
                    return $row;
                }
            }
        }

        return null;
    }

    /**
     * The signatures of each agreement's state, as the list gives them, in the states' order.
     *
     * @param  list<PersonAgreementState>  $states  Where the person stands in each agreement.
     * @return list<list<AgreementSignature>>
     */
    private function signatureRows(array $states): array
    {
        $signed = [];
        foreach ($states as $state) {
            $signed = [...$signed, ...$state->signatures];
        }
        $people = $this->signatures->peopleNamedBy($signed);
        $scanned = $this->scans->scanned($signed);
        $rows = [];
        foreach ($states as $state) {
            $signatures = [];
            foreach ($state->signatures as $signature) {
                $signatures[] = AgreementSignature::of($signature, $state->agreement->publicId(), $state->versionNumbers[$signature->document_version_id], $people, isset($state->counting[$signature->id]), isset($state->voided[$signature->id]), isset($scanned[$signature->id]));
            }
            $rows[] = $signatures;
        }

        return $rows;
    }

    /**
     * Its name: agreements.
     */
    #[\Override]
    public function name(): PersonInclude
    {
        return PersonInclude::Agreements;
    }

    /**
     * The list's own permission.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MembersAgreementSignatureView, Permission::MembersAgreementSignatureMineView];
    }

    /**
     * It asks no reauthentication.
     */
    #[\Override]
    public function reauthentication(): Reauthentication
    {
        return Reauthentication::None;
    }

    /**
     * The list's own scopes.
     *
     * @return non-empty-list<TokenScope>
     */
    #[\Override]
    public function scopes(): array
    {
        return [TokenScope::Everything];
    }

    /**
     * None: its list names no private class of the person.
     */
    #[\Override]
    public function getVisibilityClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * The statements that read the page, which do not grow with the number of agreements, signatures or records:
     * the agreements in use and whom each is asked of, the sets they are for read once for each set however many
     * records they name (a member's standing read once for the three sets of members together, the most of it), the
     * agreements that must be signed, their current versions, the person's signatures, the versions they signed,
     * the people the signatures name, and which signatures have their scan kept. Two more count the list's total.
     * Measured with an agreement in use for every set a document may be for, with room for the reads of a person
     * who completed a program whose certification removes people from its set.
     */
    #[\Override]
    public function statements(): int
    {
        return 38;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function getListOperationId(): string
    {
        return 'listPersonAgreements';
    }

    /**
     * Fifty, the list's own default page.
     */
    #[\Override]
    public function size(): int
    {
        return PageRequest::DEFAULT_LIMIT;
    }

    /**
     * None: it is a list.
     */
    #[\Override]
    public function resource(): ?string
    {
        return null;
    }

    /**
     * The first page of where the person stands in each agreement, with the list's total.
     *
     * @param  object  $record  The person, a {@see Person}.
     * @param  Caller  $caller  Who is calling.
     *
     * @throws \LogicException When the record is not a person.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): PersonAgreementList|Refusal
    {
        if (! $record instanceof Person) {
            throw new \LogicException('The agreements are an include of a person.');
        }

        return $this->page($record, new PageRequest(null, PageRequest::DEFAULT_LIMIT, returnTotalSize: true));
    }
}
