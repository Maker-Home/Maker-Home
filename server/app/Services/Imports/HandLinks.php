<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Notifications\ChatAccounts;
use App\Contracts\People\HouseholdRepository;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Imports\ImportLinkEnd;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\ImportType;
use App\Models\Imports\ImportLink;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\People\UnmergedPeople;
use App\Support\Api\StandardRefusals;
use App\Support\Audit\RecordGone;
use App\Support\Imports\UndoneLinks;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * What an admin settles by hand of what a run could not settle by itself, so that nothing is guessed and
 * every record still comes to rest (MIG-3, W-71).
 *
 * A source's record of a person that a run could not place is linked to a person here, the link a run would
 * have made, audited as the admin's, which the next run brings the person up to date from, a person who
 * signs in here keeping their own details as from any link (MIG-25); only a record the newest finished run of
 * the whole source listed as not placed and could read, or one whose link an admin undid, is linked, and only
 * to a person no record of the same source leads to, so a link by hand never moves or doubles one a run
 * made. A link of a person made by mistake is undone: it ends with the links of that person's membership
 * records, the person's details stay, the source stops being in charge of them, the person leaves a household
 * the source brought, their place closed today, its payer staying until a run gives it another payer, which
 * then takes them out, a chat account the import tied to them from those records is untied and one tied by
 * hand is theirs to keep, the memberships no record of the source leads to stay as they are and are answered
 * for an admin to settle, and the record waits to be linked again, when the next run places its memberships
 * afresh for the person it is linked to, a record whose undone link led to the person linked to them again
 * beside another record of theirs as for a person merged from two. Each is refused while a run of the source waits or runs, since that run could
 * place the same record, and while a link cannot end or cannot name the person of a membership record.
 */
final readonly class HandLinks
{
    /**
     * @param  ImportLinks  $links  Makes and ends the links.
     * @param  ImportRuns  $runs  What the newest run listed, and whether one is under way.
     * @param  UnmergedPeople  $standing  Holds the person's row, standing, for the write.
     * @param  HouseholdRepository  $households  The household a person undone is taken out of.
     * @param  ChatAccounts  $chatAccounts  Unties the chat account an undone record tied.
     */
    public function __construct(
        private ImportLinks $links,
        private ImportRuns $runs,
        private UnmergedPeople $standing,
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
     *                            `unavailable` while a migration the hand links need is pending;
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
        // Held, so two links of one undone record at once take turns, and the second finds it linked (MIG-3).
        $ended = $this->links->ended($pluginId, ImportLinkType::Person, $reference, hold: true);
        $undone = $ended?->end_type === ImportLinkEnd::Undone;
        if ($this->links->find($pluginId, ImportLinkType::Person, $reference) !== null || ! ($undone || $this->runs->latestListsAsNotPlaced($pluginId, ImportType::People, $reference))) {
            return new Refusal(RefusalCode::UnknownReference, 'That record is not one the source\'s latest run could not place.', 'Only a person\'s record the newest finished full run of the whole source, or an incremental run since it, listed as linkable, or one whose link was undone, and not linked since, is linked by hand.', ['sourceReference' => 'Not a record waiting to be placed.']);
        }
        // A person merged from two records whose links were undone takes each of them back (MIG-3, MEM-14).
        $wasTheirs = $undone && $ended->person_id === $person->id;
        if (! $wasTheirs && $this->links->isLinked($pluginId, ImportLinkType::Person, $person->id)) {
            return new Refusal(RefusalCode::UnknownReference, 'A record of that source is linked to this person already.', 'A person is linked by hand only from a source no record of which leads to them.', ['personId' => 'Linked from that source already.']);
        }

        return $this->links->link($pluginId, ImportLinkType::Person, $reference, $person->id);
    }

    /**
     * Undo the link of every record of a source that leads to a person, inside the caller's transaction:
     * each ends as undone, and so does each live link of those records' memberships (MIG-3), so nothing
     * the records placed is written from them for this person again. The person leaves a household the
     * source brought, unless they pay for it: a payer stays until a run gives it another payer, and the
     * run then takes them out. Each chat account the import tied to them from those records is untied, a
     * tie made by hand staying theirs (SLK-2). Their details and memberships stay as they stand,
     * for an admin to settle.
     *
     * @param  InstalledPlugin  $source  The import source, in use.
     * @param  Person  $person  The person here.
     * @return UndoneLinks|Refusal What was undone, and what the records placed; a refusal:
     *                             `runInProgress` while a run of the source waits or runs; `unavailable`
     *                             while a migration the hand links need is pending; `notFound` when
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
     * Why a link cannot be made or undone by hand now, if it cannot.
     *
     * @param  InstalledPlugin  $source  The import source.
     * @param  int  $pluginId  Its plugin record.
     * @return ?Refusal A refusal: `runInProgress` while a run of the source waits or runs; `unavailable`
     *                  while a link cannot end or cannot name the person of a membership record.
     */
    private function refusal(InstalledPlugin $source, int $pluginId): ?Refusal
    {
        if (! $this->links->canSettleByHand()) {
            return new Refusal(RefusalCode::Unavailable, 'Records cannot be linked or unlinked manually until the server\'s upgrade has finished.', 'A migration that the import\'s links need to end or to follow their person is pending.');
        }

        return $this->runs->underWay($pluginId) ? ImportRuns::inProgress($source) : null;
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
