<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\ActorContext;
use App\Contracts\Memberships\Memberships;
use App\Enums\ActorKind;
use App\Enums\ActorOrigin;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\CredentialKind;
use App\Enums\Imports\ImportLinkEnd;
use App\Enums\Imports\ImportLinkKind;
use App\Enums\Integrations\ImportKind;
use App\Enums\Memberships\MembershipWriter;
use App\Models\Imports\ImportLink;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\People\Person;
use App\Services\People\StandingPeople;
use App\Support\Api\StandardRefusals;
use App\Support\Audit\Actor;
use App\Support\Audit\RecordGone;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;

/**
 * What an admin settles by hand of what a run could not settle by itself (docs/design.md MIG-3, R90,
 * R117, R229, R251 to R253, W-71), so that nothing is guessed and every record still comes to rest:
 *
 * - A source's record of a person that a run could not place is linked to a person here: the link is the
 *   one a run would have made, audited as the admin's; the next run brings the person up to date from
 *   it, and a person who signs in here keeps their own details, as from any link (MIG-25). Only a record
 *   that the newest finished run of the whole source listed as not placed and could read, or one whose
 *   link an admin undid, is linked, and only to a person no record of the same source leads to, so a
 *   link by hand never moves or doubles one a run made.
 * - A link of a person made by mistake is undone: it ends, the person's details stay as they are, the
 *   source is no longer in charge of them, and the record waits to be linked again by hand.
 * - A record linked here that the newest whole run listed as no longer given is settled: its link ends
 *   as settled, so it is listed and counted no more, and a membership's spans can be ended on a day the
 *   admin gives, as the import would correct them, for the admin. A record the source gives again later
 *   is placed as a new one would be.
 *
 * Each is refused while a run of the source waits or runs, since that run could place the same record.
 */
final readonly class HandLinks
{
    /** The cause a settlement's corrections are recorded under. */
    private const string SETTLEMENT_CAUSE = 'importSettlement';

    /**
     * @param  ImportLinks  $links  Makes and ends the links.
     * @param  ImportRuns  $runs  What the newest run listed, and whether one is under way.
     * @param  StandingPeople  $standing  Holds the person's row, standing, for the write.
     * @param  Memberships  $memberships  Ends a membership's spans on a settlement.
     * @param  ActorContext  $actors  Records a settlement's corrections as the import's, for the admin.
     */
    public function __construct(
        private ImportLinks $links,
        private ImportRuns $runs,
        private StandingPeople $standing,
        private Memberships $memberships,
        private ActorContext $actors,
    ) {}

    /**
     * Link a source's record of a person to a person, inside the caller's transaction.
     *
     * @param  InstalledProvider  $source  The import source, in use.
     * @param  string  $reference  The source's id for the record.
     * @param  Person  $person  The person here.
     * @return ImportLink|Refusal A refusal: `runInProgress` while a run of the source waits or runs;
     *                            `unknownReference` naming `sourceReference` for a record the newest
     *                            finished run of the whole source did not list as not placed and readable,
     *                            whose link was not undone, or that is linked since, or naming `personId`
     *                            for a person a record of the source is linked to.
     *
     * @throws RecordGone When the person was merged into another.
     * @throws \LogicException When the source is not one installed with a record.
     */
    public function linkPerson(InstalledProvider $source, string $reference, Person $person): ImportLink|Refusal
    {
        $providerId = self::providerOf($source);
        $this->standing->hold($person);
        if ($this->runs->underWay($providerId)) {
            return ImportRuns::inProgress($source);
        }
        $undone = $this->links->ended($providerId, ImportLinkKind::Person, $reference)?->end_kind === ImportLinkEnd::Undone;
        if ($this->links->find($providerId, ImportLinkKind::Person, $reference) !== null || ! ($undone || $this->runs->latestListsAsNotPlaced($providerId, ImportKind::People, $reference))) {
            return new Refusal(RefusalCode::UnknownReference, 'That record is not one the source\'s latest run could not place.', 'Only a person\'s record the newest finished run of the whole source listed as linkable, or one whose link was undone, and not linked since, is linked by hand.', ['sourceReference' => 'Not a record waiting to be placed.']);
        }
        if ($this->links->isLinked($providerId, ImportLinkKind::Person, $person->id)) {
            return new Refusal(RefusalCode::UnknownReference, 'A record of that source is linked to this person already.', 'A person is linked by hand only from a source no record of which leads to them.', ['personId' => 'Linked from that source already.']);
        }

        return $this->links->link($providerId, ImportLinkKind::Person, $reference, $person->id);
    }

    /**
     * Undo the link of every record of a source that leads to a person, inside the caller's transaction:
     * each ends as undone, and the person's details stay as they stand.
     *
     * @param  InstalledProvider  $source  The import source, in use.
     * @param  Person  $person  The person here.
     * @return list<ImportLink>|Refusal The links undone; a refusal: `runInProgress` while a run of the
     *                                  source waits or runs; `notFound` when no record of it leads to
     *                                  the person.
     *
     * @throws RecordGone When the person was merged into another.
     * @throws \LogicException When the source is not one installed with a record.
     */
    public function unlinkPerson(InstalledProvider $source, Person $person): array|Refusal
    {
        $providerId = self::providerOf($source);
        $this->standing->hold($person);
        if ($this->runs->underWay($providerId)) {
            return ImportRuns::inProgress($source);
        }
        $undone = [];
        while (($link = $this->links->to($providerId, ImportLinkKind::Person, $person->id)) !== null) {
            $undone[] = $this->links->end($link, ImportLinkEnd::Undone);
        }

        return $undone === [] ? StandardRefusals::notFound() : $undone;
    }

    /**
     * Settle a record linked here that the source no longer gives, inside the caller's transaction: its
     * link ends as settled, and for a membership, where a day is given, each of its spans that reads later
     * is corrected to that day, never below the span's own first day.
     *
     * @param  InstalledProvider  $source  The import source, in use.
     * @param  string  $kind  The kind the run's line names: `people`, `households` or `memberships`.
     * @param  string  $reference  The source's id for the record.
     * @param  ?string  $endsOn  The membership's last day, `Y-m-d`; null to end nothing.
     * @return ImportLink|Refusal The link, ended; a refusal: `runInProgress` while a run of the source
     *                            waits or runs; `unknownReference` naming `sourceReference` for a record
     *                            the newest finished run of the whole source did not list as no longer
     *                            given, or settled since; `malformed` naming `endsOn` for a day given for
     *                            a record that is not a membership's; `inChargeElsewhere` for a day given
     *                            for a membership this system bills, which it ends itself.
     *
     * @throws \LogicException When the source is not one installed with a record.
     */
    public function settleGone(InstalledProvider $source, string $kind, string $reference, ?string $endsOn): ImportLink|Refusal
    {
        $providerId = self::providerOf($source);
        if ($this->runs->underWay($providerId)) {
            return ImportRuns::inProgress($source);
        }
        $linkKind = ImportRuns::linkKindOf($kind);
        $link = $linkKind === null ? null : $this->links->find($providerId, $linkKind, $reference);
        if ($link === null || ! $this->runs->latestListsAsGone($providerId, $kind, $reference)) {
            return new Refusal(RefusalCode::UnknownReference, 'That record is not one the source\'s latest run listed as no longer given.', 'Only a record the newest finished run of the whole source listed as no longer given, and not settled since, is settled.', ['sourceReference' => 'Not a record waiting to be settled.']);
        }
        if ($endsOn !== null) {
            if ($linkKind !== ImportLinkKind::Membership) {
                return StandardRefusals::malformed(['endsOn' => 'Only a membership is ended on a day.']);
            }
            $membership = Membership::query()->whereKey($link->localId())->firstOrFail();
            if (! $membership->isInChargeElsewhere()) {
                return new Refusal(RefusalCode::InChargeElsewhere, 'This system bills that membership, so it is ended here, not by settling the record.', 'endsOn is for a membership the import source bills; endMembership ends one assigned here.', ['endsOn' => 'This system bills it.']);
            }
            $refusal = $this->endSpans($membership, $endsOn);
            if ($refusal !== null) {
                return $refusal;
            }
        }

        return $this->links->end($link, ImportLinkEnd::Settled);
    }

    /**
     * Correct each span of a membership the import source bills that reads later than a day, as the
     * import corrects one, recorded for the admin acting.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $endsOn  The last day, `Y-m-d`.
     */
    private function endSpans(Membership $membership, string $endsOn): ?Refusal
    {
        $current = $this->actors->current();
        // The import's writer is the only one of a membership the source bills: the system as the import, for the admin.
        $actor = new Actor(
            origin: ActorOrigin::Import,
            kind: ActorKind::System,
            credentialKind: CredentialKind::None,
            requestId: $current?->requestId,
            forPersonId: $current === null ? null : ($current->personId ?? $current->forPersonId),
            cause: self::SETTLEMENT_CAUSE,
        );

        return $this->actors->actingAs($actor, function () use ($membership, $endsOn): ?Refusal {
            foreach (MembershipPeriod::query()->where('membership_id', $membership->id)->orderBy('id')->get() as $period) {
                $end = $this->memberships->paidThrough($period);
                $target = max($endsOn, $period->starts_on);
                if ($end !== null && $target >= $end) {
                    continue;
                }
                $corrected = $this->memberships->correctPeriod($period, $target, MembershipWriter::Import);
                if ($corrected instanceof Refusal) {
                    return $corrected;
                }
            }

            return null;
        });
    }

    /**
     * The provider record of a source in use.
     *
     * @param  InstalledProvider  $source  The source.
     *
     * @throws \LogicException When it has no record.
     */
    private static function providerOf(InstalledProvider $source): int
    {
        return $source->recordId ?? throw new \LogicException('An import source in use has a provider record.');
    }
}
