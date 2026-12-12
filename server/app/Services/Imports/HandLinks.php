<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Notifications\ChatAccounts;
use App\Contracts\People\HouseholdRepository;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Imports\ImportLinkEnd;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\ImportType;
use App\Enums\Memberships\MembershipWriter;
use App\Models\Imports\ImportLink;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\People\Person;
use App\Services\People\UnmergedPeople;
use App\Support\Api\StandardRefusals;
use App\Support\Audit\RecordGone;
use App\Support\Imports\UndoneLinks;
use App\Support\Integrations\InstalledPlugin;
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
 * - A link of a person made by mistake is undone: it ends, and so do the links of that person's
 *   membership records, the person's details stay as they are, the source is no longer in charge of
 *   them, and the record waits to be linked again by hand. The person leaves a household the source
 *   brought, their place closed today, as a settlement takes them out of one; its payer stays until a
 *   run gives it another payer, which then takes them out. A chat account the import tied to them from
 *   those records is untied, and one tied by hand is theirs to keep. The memberships no record of the
 *   source leads to now stay as they are and are answered for an admin to settle. Linked again, the next
 *   run places the records' memberships afresh for the person they are linked to. A record whose undone
 *   link led to the person is linked to them again beside another record of theirs, as for a person
 *   merged from two.
 * - A record linked here that the newest whole run listed as no longer given is settled: its link ends
 *   as settled, so it is listed and counted no more. A membership's spans can be ended on a day the
 *   admin gives, corrected as the import would correct them, in the admin's own name through the
 *   memberships part's writer for a settlement. A person's record takes the person out of a household
 *   the source brought, and the links of their membership records to its membership end with it; the
 *   payer of one is refused until someone else pays for it. A person another live record of the source
 *   still leads to, as one merged from two records, stays where that record puts them. A record the
 *   source gives again later is placed as a new one would be.
 *
 * Each is refused while a run of the source waits or runs, since that run could place the same record,
 * and while the migration that lets a link end, or the one that keeps the person of a membership
 * record's link, is pending.
 */
final readonly class HandLinks
{
    /**
     * @param  ImportLinks  $links  Makes and ends the links.
     * @param  ImportRuns  $runs  What the newest run listed, and whether one is under way.
     * @param  UnmergedPeople  $standing  Holds the person's row, standing, for the write.
     * @param  MembershipRepository  $memberships  Ends a membership's spans on a settlement.
     * @param  HouseholdRepository  $households  The household a person settled or undone is taken out of.
     * @param  ChatAccounts  $chatAccounts  Unties the chat account an undone record tied.
     */
    public function __construct(
        private ImportLinks $links,
        private ImportRuns $runs,
        private UnmergedPeople $standing,
        private MembershipRepository $memberships,
        private HouseholdRepository $households,
        private ChatAccounts $chatAccounts,
    ) {}

    /**
     * Link a source's record of a person to a person, inside the caller's transaction.
     *
     * @param  InstalledPlugin  $source  The import source, in use.
     * @param  string  $reference  The source's id for the record.
     * @param  Person  $person  The person here.
     * @return ImportLink|Refusal A refusal: `runInProgress` while a run of the source waits or runs;
     *                            `unavailable` while a migration the hand settlements need is pending;
     *                            `unknownReference` naming `sourceReference` for a record the newest
     *                            finished run of the whole source did not list as not placed and readable,
     *                            whose link was not undone, or that is linked since, another link of it
     *                            made at the same moment included, or naming `personId` for a person a
     *                            record of the source is linked to, unless the record's undone link led
     *                            to that person.
     *
     * @throws RecordGone When the person was merged into another.
     * @throws \LogicException When the source is not one installed with a record.
     */
    public function linkPerson(InstalledPlugin $source, string $reference, Person $person): ImportLink|Refusal
    {
        $pluginId = self::pluginOf($source);
        $this->standing->hold($person);
        $refusal = $this->refusal($source, $pluginId);
        if ($refusal !== null) {
            return $refusal;
        }
        // Held, so two links of one undone record at once take turns, and the second finds it linked (R229).
        $ended = $this->links->ended($pluginId, ImportLinkType::Person, $reference, hold: true);
        $undone = $ended?->end_type === ImportLinkEnd::Undone;
        if ($this->links->find($pluginId, ImportLinkType::Person, $reference) !== null || ! ($undone || $this->runs->latestListsAsNotPlaced($pluginId, ImportType::People, $reference))) {
            return new Refusal(RefusalCode::UnknownReference, 'That record is not one the source\'s latest run could not place.', 'Only a person\'s record the newest finished full run of the whole source, or an incremental run since it, listed as linkable, or one whose link was undone, and not linked since, is linked by hand.', ['sourceReference' => 'Not a record waiting to be placed.']);
        }
        // A person merged from two records whose links were undone takes each of them back (R253, MEM-14).
        $wasTheirs = $undone && $ended->person_id === $person->id;
        if (! $wasTheirs && $this->links->isLinked($pluginId, ImportLinkType::Person, $person->id)) {
            return new Refusal(RefusalCode::UnknownReference, 'A record of that source is linked to this person already.', 'A person is linked by hand only from a source no record of which leads to them.', ['personId' => 'Linked from that source already.']);
        }

        return $this->links->link($pluginId, ImportLinkType::Person, $reference, $person->id);
    }

    /**
     * Undo the link of every record of a source that leads to a person, inside the caller's transaction:
     * each ends as undone, and so does each live link of those records' memberships (R253), so nothing
     * the records placed is written from them for this person again. The person leaves a household the
     * source brought, unless they pay for it: a payer stays until a run gives it another payer, and the
     * run then takes them out. Each chat account the import tied to them from those records is untied, a
     * tie made by hand staying theirs (SLK-2, D193). Their details and memberships stay as they stand,
     * for an admin to settle.
     *
     * @param  InstalledPlugin  $source  The import source, in use.
     * @param  Person  $person  The person here.
     * @return UndoneLinks|Refusal What was undone, and what the records placed; a refusal:
     *                             `runInProgress` while a run of the source waits or runs; `unavailable`
     *                             while a migration the hand settlements need is pending; `notFound` when
     *                             no record of it leads to the person.
     *
     * @throws RecordGone When the person was merged into another.
     * @throws \LogicException When the source is not one installed with a record, or the people part
     *                         refuses a person who does not pay for a household their leaving it.
     */
    public function unlinkPerson(InstalledPlugin $source, Person $person): UndoneLinks|Refusal
    {
        $pluginId = self::pluginOf($source);
        $this->standing->hold($person);
        $refusal = $this->refusal($source, $pluginId);
        if ($refusal !== null) {
            return $refusal;
        }
        $undone = [];
        while (($link = $this->links->to($pluginId, ImportLinkType::Person, $person->id)) !== null) {
            $undone[] = $this->links->end($link, ImportLinkEnd::Undone);
        }
        if ($undone === []) {
            return StandardRefusals::notFound();
        }
        $memberships = [];
        foreach ($this->links->ofPersonRecords($pluginId, array_map(static fn (ImportLink $link): string => $link->source_reference, $undone)) as $link) {
            $memberships[] = $this->links->end($link, ImportLinkEnd::Undone);
        }
        $leftOver = [];
        foreach (array_values(array_unique(array_map(static fn (ImportLink $link): int => $link->localId(), $memberships))) as $membershipId) {
            if ($this->links->toMemberships($pluginId, [$membershipId]) === []) {
                $leftOver[] = Membership::query()->whereKey($membershipId)->firstOrFail();
            }
        }
        foreach ($undone as $link) {
            if ($link->linked_chat_account !== null) {
                $this->chatAccounts->unlinkImported($person, $link->linked_chat_account);
            }
        }
        $household = $this->households->findForPerson($person);
        if ($household === null || ! $this->links->isLinked($pluginId, ImportLinkType::Household, $household->id)) {
            return new UndoneLinks($undone, $memberships, $leftOver, null, null);
        }
        if ($household->payer_person_id === $person->id) {
            return new UndoneLinks($undone, $memberships, $leftOver, $household, null);
        }
        $removed = $this->households->remove($household, $person);
        if ($removed instanceof Refusal) {
            throw new \LogicException('A person in a household who does not pay for it leaves it.');
        }

        return new UndoneLinks($undone, $memberships, $leftOver, null, $household);
    }

    /**
     * Settle a record linked here that the source no longer gives, inside the caller's transaction: its
     * link ends as settled, and for a membership, where a day is given, each of its spans that reads later
     * is corrected to that day, never below the span's own first day.
     *
     * @param  InstalledPlugin  $source  The import source, in use.
     * @param  string  $type  The type the run's line names: `people`, `households` or `memberships`.
     * @param  string  $reference  The source's id for the record.
     * @param  ?string  $endsOn  The membership's last day, `Y-m-d`; null to end nothing.
     * @return ImportLink|Refusal The link, ended; a refusal: `runInProgress` while a run of the source
     *                            waits or runs; `unavailable` while a migration the hand settlements need
     *                            is pending; `unknownReference` naming `sourceReference` for a record the
     *                            newest finished run of the whole source did not list as no longer given,
     *                            or settled since; `invalidArgument` naming `endsOn` for a day given for a
     *                            record that is not a membership's; `inChargeElsewhere` for a day given
     *                            for a membership this system bills, which it ends itself;
     *                            `stillDependedOn` for a person's record whose person pays for a household
     *                            the source brought, until someone else pays for it, unless another live
     *                            record of the source leads to that person.
     *
     * @throws \LogicException When the source is not one installed with a record.
     */
    public function settleGone(InstalledPlugin $source, string $type, string $reference, ?string $endsOn): ImportLink|Refusal
    {
        $pluginId = self::pluginOf($source);
        $refusal = $this->refusal($source, $pluginId);
        if ($refusal !== null) {
            return $refusal;
        }
        $linkType = ImportRuns::linkTypeOf($type);
        $link = $linkType === null ? null : $this->links->find($pluginId, $linkType, $reference);
        if ($link === null || ! $this->runs->latestListsAsGone($pluginId, $type, $reference)) {
            return new Refusal(RefusalCode::UnknownReference, 'That record is not one the source\'s latest run listed as no longer given.', 'Only a record the newest finished run of the whole source listed as no longer given, and not settled since, is settled.', ['sourceReference' => 'Not a record waiting to be settled.']);
        }
        if ($endsOn !== null) {
            if ($linkType !== ImportLinkType::Membership) {
                return StandardRefusals::invalidArgument(['endsOn' => 'Only a membership is ended on a day.']);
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
        if ($linkType === ImportLinkType::Person) {
            $refusal = $this->leaveHousehold($pluginId, $link);
            if ($refusal !== null) {
                return $refusal;
            }
        }

        return $this->links->end($link, ImportLinkEnd::Settled);
    }

    /**
     * Take the person of a gone record out of a household the source brought, and end the links of
     * their membership records to its membership, in the admin's name (R117, R251).
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportLink  $link  The live link of the person's record.
     * @return ?Refusal A refusal with code `stillDependedOn` for the household's payer; null once done,
     *                  or where they are in no household the source brought, or another live record of
     *                  the source leads to them, which then keeps them where it puts them (MEM-14).
     */
    private function leaveHousehold(int $pluginId, ImportLink $link): ?Refusal
    {
        $person = Person::query()->whereKey($link->localId())->first();
        $household = $person === null ? null : $this->households->findForPerson($person);
        if ($person === null || $household === null || ! $this->links->isLinked($pluginId, ImportLinkType::Household, $household->id)) {
            return null;
        }
        if ($this->links->personReferences($pluginId, [$person->id]) !== [$link->source_reference]) {
            return null;
        }
        $removed = $this->households->remove($household, $person);
        if ($removed instanceof Refusal) {
            return $removed;
        }
        $this->links->leaveHousehold($pluginId, $household->id, $this->links->personReferences($pluginId, [$person->id]));

        return null;
    }

    /**
     * Why a hand settlement cannot be made now, if it cannot.
     *
     * @param  InstalledPlugin  $source  The import source.
     * @param  int  $pluginId  Its plugin record.
     * @return ?Refusal A refusal: `runInProgress` while a run of the source waits or runs; `unavailable`
     *                  while the migration that lets a link end, or the one that keeps the person of a
     *                  membership record's link, is pending.
     */
    private function refusal(InstalledPlugin $source, int $pluginId): ?Refusal
    {
        if (! $this->links->canSettleByHand()) {
            return new Refusal(RefusalCode::Unavailable, 'Records cannot be linked or settled manually until the server\'s upgrade has finished.', 'A migration that the import\'s links need to end or to follow their person is pending.');
        }

        return $this->runs->underWay($pluginId) ? ImportRuns::inProgress($source) : null;
    }

    /**
     * Correct each span of a membership the import source bills that reads later than a day, as the
     * import corrects one, in the name of the admin acting, through the writer the biller guard allows a
     * settlement (MIG-25, AUD-1).
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $endsOn  The last day, `Y-m-d`.
     */
    private function endSpans(Membership $membership, string $endsOn): ?Refusal
    {
        foreach (MembershipPeriod::query()->where('membership_id', $membership->id)->orderBy('id')->get() as $period) {
            $end = $this->memberships->getPaidThrough($period);
            $target = max($endsOn, $period->starts_on);
            if ($end !== null && $target >= $end) {
                continue;
            }
            $corrected = $this->memberships->correctPeriod($period, $target, MembershipWriter::Settlement);
            if ($corrected instanceof Refusal) {
                return $corrected;
            }
        }

        return null;
    }

    /**
     * The plugin record of a source in use.
     *
     * @param  InstalledPlugin  $source  The source.
     *
     * @throws \LogicException When it has no record.
     */
    private static function pluginOf(InstalledPlugin $source): int
    {
        return $source->recordId ?? throw new \LogicException('An import source in use has a plugin record.');
    }
}
