<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\People\ContactDetailsOwnership;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\PossibleDuplicates;
use App\Contracts\People\SignInAddressRepository;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Imports\ImportLinkEnd;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Imports\ImportOutcome;
use App\Enums\Imports\ImportStepPlace;
use App\Enums\Integrations\ImportType;
use App\Enums\Integrations\PluginReferenceType;
use App\Enums\People\ContactPointType;
use App\Enums\People\SignInAddressResult;
use App\Models\Imports\ImportLink;
use App\Models\Memberships\Membership;
use App\Models\People\ContactPoint;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\Ledger\Ledger;
use App\Services\SignInPages\Passwords;
use App\Support\Imports\ImportedPerson;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportTally;
use App\Support\Imports\LineDetails;
use App\Support\Imports\RecordRefused;
use App\Support\Integrations\InstalledPlugin;
use App\Support\People\NewPerson;
use App\Support\People\UpdateDetailsRequest;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Places a source's people and the households they name, through the people part's services only, each record in a transaction of its own (MIG-2, MIG-3, MIG-25).
 *
 * A person is found by their link first; a person two records lead to, since a merge, is brought up to
 * date from the older link alone. With no link, an email address is the key, whatever the name and day of
 * birth, but only an address known to be the person's: their sign-in address, or one an import wrote on a
 * person whose details a source is in charge of. An address two people hold or one a person typed for
 * their own messages, confirmed or not, matches nobody, and the record is listed for an admin to link by
 * hand; one nobody holds makes the person; a record with no address is matched by name and day of birth,
 * one candidate linked and two listed. A person who has set a password here keeps their own details
 * (MIG-25): they are linked, counted refused and never written, while their access cards are still brought,
 * since access is this system's from the start. A person brought with an address and no sign-in address is
 * given that address to sign in with, so "forgot password" finds them, and one another person signs in
 * with stays theirs for messages alone (MIG-4). A detail the source does not give is left as it is, and a
 * run writes nothing for a person it would not change. Households are placed after every person: made
 * with the one payer the source names, joined, left with the place closed on its last day, and their payer
 * changed as the source's is, in two rounds so a move between households settles; one named by nobody or
 * two as its payer is listed and left, and one a membership this system bills covers is never changed.
 * A person made who looks like someone on record is listed by the person made (MEM-14). A whole run ends
 * what the source stopped giving, silently (MIG-3, MIG-22): a person's link, the person's record staying,
 * who leaves a household the source brought unless they pay for it, and a household no record names,
 * everyone leaving it and its payer closing it, unless a membership this system bills covers it.
 */
final readonly class PeopleImport
{
    /** What the run lists of a person's record it ended the link of. */
    public const string GONE = 'The source no longer gives their record, so its link ended. Their record here stays.';

    /** What the run lists of a person's record it ended the link of who stays in a household a membership this system bills covers. */
    public const string GONE_COVERED = 'The source no longer gives their record, so its link ended. They stay in their household here, which a membership billed here covers.';

    /** The step of a person's record that matches nobody here. */
    private const string LINK_IT = 'Link their record to a person here';

    /** What the run lists of a record the source stopped giving while a link cannot end so, with the record in the words of its line: "their record", "this membership". */
    public const string UPGRADE_PENDING = 'The source no longer gives %s, but the server\'s upgrade has not finished, so the import leaves it.';

    /**
     * @param  ConnectionResolverInterface  $connections  Each record's transaction. Its default connection is asked at each call.
     * @param  PersonRepository  $people  Makes and changes people.
     * @param  HouseholdRepository  $households  Makes households and adds people to them.
     * @param  SignInAddressRepository  $signIns  A person's sign-in address, and the first one the import gives.
     * @param  Passwords  $passwords  Whether a person has set a password here, and so signs in here.
     * @param  PossibleDuplicates  $duplicates  Whether a person made looks like someone on record.
     * @param  ImportLinks  $links  The links.
     * @param  ContactDetailsOwnership  $charge  Whether an import source is in charge of a person's details.
     * @param  ImportedChatAccounts  $chatAccounts  Ties the chat account a record names.
     * @param  Ledger  $ledger  The ledger locks of a household's payers, which a change of its payer takes.
     * @param  ImportedAccessCards  $accessCards  Brings the access cards a record names.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private PersonRepository $people,
        private HouseholdRepository $households,
        private SignInAddressRepository $signIns,
        private Passwords $passwords,
        private PossibleDuplicates $duplicates,
        private ImportLinks $links,
        private ContactDetailsOwnership $charge,
        private ImportedChatAccounts $chatAccounts,
        private Ledger $ledger,
        private ImportedAccessCards $accessCards,
    ) {}

    /**
     * Place one record of people.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $sourceName  The source's name, which a step done there names.
     * @param  ImportedRecord  $record  The record.
     * @param  ImportTally  $tally  What the run has done.
     * @param  ?InstalledPlugin  $chatTransport  The chat transport the source's chat accounts are at; null for none.
     * @param  bool  $dryRun  Whether the run writes nothing, which its caller rolls back: no access card is
     *                        assigned or unassigned then, so a dry run never holds the cards' lock.
     */
    public function place(int $pluginId, string $sourceName, ImportedRecord $record, ImportTally $tally, ?InstalledPlugin $chatTransport = null, bool $dryRun = false): void
    {
        $tally->read(ImportType::People, $record->externalId);
        $imported = ImportedPerson::from($record);
        if (is_string($imported)) {
            // A record that cannot be read is corrected at the source, never linked by hand.
            $tally->unplaced(ImportType::People->value, $record->externalId, $imported, details: new LineDetails(name: ImportFields::text($record->fields, ImportFields::NAME), step: "Correct their record at {$sourceName}; the next run reads it again", stepAt: ImportStepPlace::Source));

            return;
        }
        // The source still gives the household a record names, whether or not the record is placed (MIG-3).
        $tally->householdNamed($imported->householdReference);
        $link = $this->links->find($pluginId, ImportLinkType::Person, $imported->externalId);
        $person = $link === null ? null : Person::query()->whereKey($link->localId())->first();
        if ($person === null) {
            if ($link === null && $this->links->ended($pluginId, ImportLinkType::Person, $imported->externalId)?->end_type === ImportLinkEnd::Undone) {
                $tally->unplaced(ImportType::People->value, $imported->externalId, 'Their link to a person here was undone, so they match nobody.', true, details: new LineDetails(name: $imported->name, step: self::LINK_IT));

                return;
            }
            $candidates = $this->candidates($pluginId, $imported);
            if (is_string($candidates)) {
                $tally->unplaced(ImportType::People->value, $imported->externalId, $candidates, true, details: new LineDetails(name: $imported->name, step: self::LINK_IT));

                return;
            }
            if (count($candidates) > 1) {
                $tally->unplaced(ImportType::People->value, $imported->externalId, count($candidates).' people on record match them, and none is chosen.', true, details: new LineDetails(name: $imported->name, step: self::LINK_IT));

                return;
            }
            $person = $candidates[0] ?? null;
        } elseif ($this->links->to($pluginId, ImportLinkType::Person, $person->id)?->id !== $link->id) {
            // Two records of the source lead to this person since a merge: the older link alone brings their details, and the household of either counts.
            $this->noteHousehold($sourceName, $imported, $person, $tally);
            $tally->count(ImportOutcome::Refused);

            return;
        }

        try {
            $outcome = $this->connections->connection()->transaction(function () use ($pluginId, $sourceName, $imported, $person, $link, $tally, $chatTransport, $dryRun): ImportOutcome {
                if ($person === null) {
                    $made = $this->people->create(new NewPerson(
                        legalName: $imported->name,
                        dateOfBirth: self::dayOf($imported->dateOfBirth),
                        email: $imported->email,
                        phone: $imported->phone,
                        emailConfirmed: true,
                    ));
                    $madeLink = $this->links->link($pluginId, ImportLinkType::Person, $imported->externalId, $made->id);
                    $this->giveSignInAddress($imported, $made, $tally);
                    if ($this->duplicates->list($made, 1) !== []) {
                        // Listed by the person made, for an admin to compare and merge where they are one (MEM-14).
                        $tally->possibleDuplicates++;
                        $tally->difference(ImportType::People->value, $imported->externalId, 'They were created here and look like someone already on record.', $made->id, self::personLine('Compare them and merge where they are one', ImportStepPlace::Here));
                    }
                    $this->noteHousehold($sourceName, $imported, $made, $tally);
                    $this->tieChatAccount($imported, $made, $madeLink, $chatTransport, $tally);
                    $this->accessCards->bring($sourceName, $imported, $made, $madeLink, $tally, $dryRun);

                    return ImportOutcome::Made;
                }
                $this->noteHousehold($sourceName, $imported, $person, $tally);
                $changed = $link === null;
                $link ??= $this->links->link($pluginId, ImportLinkType::Person, $imported->externalId, $person->id);
                if ($this->passwords->hasChosen($person)) {
                    // A person who signs in here, having chosen a password (a temporary one an admin set does not count, SEC-69), is in charge of their own details (MIG-25): linked, never overwritten.
                    if ($changed) {
                        $tally->matchedWhoSignsIn($person->id);
                    }
                    // Until the doors move, cards are still given at the source, and access is this system's from the start: theirs are brought too.
                    $this->accessCards->bring($sourceName, $imported, $person, $link, $tally, $dryRun);

                    return ImportOutcome::Refused;
                }

                $written = $this->bringUpToDate($person, $imported, $tally);
                $written = $this->giveSignInAddress($imported, $person, $tally) || $written;
                $tied = $this->tieChatAccount($imported, $person, $link, $chatTransport, $tally);
                $carded = $this->accessCards->bring($sourceName, $imported, $person, $link, $tally, $dryRun);

                return $written || $tied || $carded || $changed ? ImportOutcome::Changed : ImportOutcome::Unchanged;
            });
        } catch (RecordRefused) {
            $outcome = ImportOutcome::Refused;
        }
        $tally->count($outcome);
    }

    /**
     * Place every household the people of a run name, and those they are in here, so this system's
     * households follow the source's (MIG-2): a person the source puts in a household joins it, one it
     * puts in none or in another leaves it, their place closed with its last day, and a change of who
     * pays for it at the source changes its payer here. Only a household the source brought is changed,
     * and only for the people this run read whose records say which household they are in: a record that
     * does not carry the field says nothing, and its person stays where they are. A household the source
     * names with nobody to pay for it, or with two, is listed as not placed and nothing about it changes.
     * One the source names nobody in any more is left by everyone, its payer last, and closed (MIG-3).
     *
     * A household that a membership this system bills covers is this system's (MIG-25): the import
     * changes nothing of it, and lists it refused. A household the run made or changed is listed as a
     * difference for an admin to look at, and the run does not wait for it; one a person who signs in here
     * joined in the run that first matched them is listed saying so (SEC-10). A run on a schedule changes
     * no household where the source, having brought households before, names one for nobody, since a field
     * map that lost the field would read so: it lists why, and a run started by hand follows the source.
     *
     * A household made here takes, as each of its people's first day, the day the source gives for that
     * person, else the first day of the household's membership, which is the earliest first day of its
     * payer's membership records, so a spouse or child stands on the days before the first import as the
     * payer does (MEM-17, MIG-2). A person who joins a household already here starts on the day the
     * source gives, else today.
     *
     * The households are settled twice over where they must be: a person moving from one to another
     * leaves the first only when it is settled, and the payer of one only once its new payer is in it, so
     * what had to wait on another household is done in a second round, and is refused only if it still
     * cannot be; what the first round did is kept and counted, and the step refused is listed beside it.
     * A person whose record puts them in a household that cannot be placed stays where they are, and is
     * listed with it. A person who leaves a household has every live link of their membership records
     * that leads to its membership ended in the same change (MIG-3), whether or not those records came in
     * the run, so the household's membership is not theirs to lose and a record of theirs read later is
     * placed afresh. A refresh of one person, or an incremental run (MIG-6), changes no payer of a household
     * already here and lists none as having no payer, since it reads only some of its people: a new payer is
     * placed by a full run, or by the incremental run's read of the payers where the change made a document.
     * A household not here yet is still made from the records read, and a person still joins or leaves one
     * on their own record.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $sourceName  The source's name, which a step done there names.
     * @param  ImportTally  $tally  What the run has done.
     * @param  bool  $wholeRun  Whether the run read the whole source: false for one person, and for an incremental run.
     * @param  bool  $unattended  Whether the run is one on a schedule, which nobody started.
     * @param  array<string, string>  $firstDays  The earliest first day of each person's membership records, `Y-m-d`, by the source's id for the person.
     */
    public function placeHouseholds(int $pluginId, string $sourceName, ImportTally $tally, bool $wholeRun = true, bool $unattended = false, array $firstDays = []): void
    {
        $placed = array_values(array_filter($tally->placedPeople(), static fn (array $entry): bool => $entry['given']));
        if ($wholeRun && $unattended && $placed !== [] && array_filter($placed, static fn (array $entry): bool => $entry['householdRef'] !== null) === [] && $this->links->countNotAmong($pluginId, ImportLinkType::Household, []) > 0) {
            $tally->difference(ImportTally::HOUSEHOLD_TYPE, '', 'The source names no household for anybody, though it gave households before, so a run on a schedule changes no household.', details: new LineDetails(step: 'Start a run by hand if the source is right'));

            return;
        }
        $named = [];
        foreach ($placed as $entry) {
            if ($entry['householdRef'] !== null) {
                $named[$entry['householdRef']][] = $entry;
            }
        }
        $hereIn = [];
        foreach ($placed as $entry) {
            $person = Person::query()->whereKey($entry['personId'])->first();
            $household = $person === null ? null : $this->households->findForPerson($person);
            $link = $household === null ? null : $this->links->to($pluginId, ImportLinkType::Household, $household->id);
            if ($link !== null) {
                $hereIn[$entry['personId']] = $link->source_reference;
                $named[$link->source_reference] ??= [];
            }
        }

        $plans = [];
        $unsettled = [];
        foreach ($named as $reference => $members) {
            $reference = (string) $reference;
            $payers = array_values(array_filter($members, static fn (array $member): bool => $member['payer']));
            $known = $this->links->find($pluginId, ImportLinkType::Household, $reference) !== null;
            if ($members !== [] && (! $known || $wholeRun) && count($payers) !== 1) {
                $tally->unplaced(ImportTally::HOUSEHOLD_TYPE, $reference, $payers === [] ? 'Nobody in this household is named as its payer at the source, so it is not placed.' : count($payers).' people in this household are named as its payer at the source, so it is not placed.', details: new LineDetails(step: "Name one payer for it at {$sourceName}", stepAt: ImportStepPlace::Source));
                $unsettled[$reference] = $members;

                continue;
            }
            if ($known && $this->billedHere($pluginId, $reference)) {
                $tally->refused(ImportTally::HOUSEHOLD_TYPE, $reference, 'This household is covered by a membership billed here, so the import changes nothing of it.', details: new LineDetails(step: SessionImport::NOTHING_TO_DO));
                $unsettled[$reference] = [];

                continue;
            }
            $payer = $payers[0] ?? null;
            $since = [];
            foreach ($members as $member) {
                $since[$member['personId']] = $member['since'];
            }
            $plans[$reference] = [
                'members' => array_map(static fn (array $member): int => $member['personId'], $members),
                'payer' => $wholeRun || ! $known ? ($payer['personId'] ?? null) : null,
                'leavers' => [],
                'since' => $since,
                'firstDay' => $payer === null ? null : ($firstDays[$payer['externalId']] ?? null),
            ];
        }
        // A person leaves a household here only for none, or for one settled in this run: one moving to a household that cannot be placed stays where they are.
        foreach ($placed as $entry) {
            $from = $hereIn[$entry['personId']] ?? null;
            if ($from === null || ! isset($plans[$from]) || $entry['householdRef'] === $from) {
                continue;
            }
            if ($entry['householdRef'] === null || isset($plans[$entry['householdRef']])) {
                $plans[$from]['leavers'][] = $entry['personId'];
            } elseif (isset($unsettled[$entry['householdRef']]) && $unsettled[$entry['householdRef']] !== []) {
                $tally->difference(ImportTally::HOUSEHOLD_TYPE, $entry['householdRef'], 'The source puts this person in this household, which cannot be placed, so they stay in their household here until it can.', $entry['personId'], new LineDetails(step: "Settle the household's line first"));
            }
        }

        $outcomes = [];
        foreach ([false, true] as $lastRound) {
            foreach ($plans as $reference => $plan) {
                $reference = (string) $reference;
                if ($lastRound && ! ($outcomes[$reference]['waits'] ?? false)) {
                    continue;
                }
                try {
                    [$outcome, $waits] = $this->connections->connection()->transaction(fn (): array => $this->settleHousehold($pluginId, $reference, $plan, $lastRound));
                } catch (RecordRefused $refused) {
                    // What the first round kept stays kept and counted; the step refused now is listed beside it.
                    $outcomes[$reference] = ['outcome' => $outcomes[$reference]['outcome'] ?? ImportOutcome::Unchanged, 'waits' => false, 'why' => $refused->refusal->message];

                    continue;
                }
                $outcomes[$reference] = ['outcome' => self::stronger($outcomes[$reference]['outcome'] ?? ImportOutcome::Unchanged, $outcome), 'waits' => $waits, 'why' => null];
            }
        }
        foreach ($outcomes as $reference => $settled) {
            $reference = (string) $reference;
            if ($settled['why'] !== null) {
                $tally->refused(ImportTally::HOUSEHOLD_TYPE, $reference, $settled['why'], details: new LineDetails(step: 'Correct it here'));
                if ($settled['outcome'] === ImportOutcome::Unchanged) {
                    continue;
                }
            }
            $tally->count($settled['outcome']);
            if ($settled['outcome'] === ImportOutcome::Made || $settled['outcome'] === ImportOutcome::Changed) {
                $this->listChanged($tally, $reference, $settled['outcome'], $plans[$reference]['members']);
            }
        }
        if ($wholeRun && $tally->readOf(ImportType::People) !== []) {
            $this->endGoneHouseholds($pluginId, $tally);
        }
    }

    /**
     * End the link of each person's record a whole run did not read (MIG-3): the person's record stays,
     * and the source is in charge of their details no more. Where no other live record of the source leads
     * to them, they leave a household the source brought that they do not pay for, their place ending
     * today and the links of their membership records to its membership ending as left the household, in
     * the same transaction; a payer stays until the households are placed, when a record that names another
     * payer takes them out. One in a household a membership this system bills covers stays in it, and their
     * line says so (MIG-25). A person another live record leads to, as one merged from two, keeps where that
     * record puts them (MEM-14). Each is counted changed and listed by the person. A read that gave nobody
     * ends nobody. While the migration that lets a link end so is pending, each is listed and left.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportTally  $tally  What the run has done.
     */
    public function endGone(int $pluginId, ImportTally $tally): void
    {
        $type = ImportType::People->value;
        $read = $tally->readOf(ImportType::People);
        if ($read === []) {
            // A source that gives nobody at all ends nobody, as one that gives no plan ends no plan.
            return;
        }
        foreach ($this->links->notAmong($pluginId, ImportLinkType::Person, $read) as $link) {
            if (! $this->links->canEndGone()) {
                $tally->difference($type, $link->source_reference, sprintf(self::UPGRADE_PENDING, 'their record'), $link->person_id, self::personLine(SessionImport::UNTIL_UPGRADED));

                continue;
            }
            $person = Person::query()->whereKey($link->localId())->first();
            $others = $person === null ? [] : array_values(array_diff($this->links->personReferences($pluginId, [$person->id]), [$link->source_reference]));
            try {
                $covered = $this->connections->connection()->transaction(function () use ($pluginId, $link, $person, $others): bool {
                    $covered = $person !== null && $others === [] && $this->leaveBroughtHousehold($pluginId, $person, $link->source_reference);
                    $this->links->end($link, ImportLinkEnd::Gone);

                    return $covered;
                });
            } catch (RecordRefused $refused) {
                $tally->refused($type, $link->source_reference, $refused->refusal->message, $link->person_id, self::personLine('Correct it here', ImportStepPlace::Here));

                continue;
            }
            if ($others !== []) {
                $tally->count(ImportOutcome::Unchanged);

                continue;
            }
            $tally->count(ImportOutcome::Changed);
            $tally->difference($type, $link->source_reference, $covered ? self::GONE_COVERED : self::GONE, $link->person_id, self::personLine(SessionImport::NOTHING_TO_DO));
        }
    }

    /**
     * Take a person out of a household the source brought that they do not pay for, inside the open
     * transaction, with the links of their membership records to its membership. A household a membership
     * this system bills covers is this system's record (MIG-25), so they stay in it.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  Person  $person  The person.
     * @param  string  $reference  The source's id for the person's record, gone.
     * @return bool Whether they stay because a membership this system bills covers the household.
     *
     * @throws RecordRefused When the people part refuses it.
     */
    private function leaveBroughtHousehold(int $pluginId, Person $person, string $reference): bool
    {
        $household = $this->households->findForPerson($person);
        $link = $household === null ? null : $this->links->to($pluginId, ImportLinkType::Household, $household->id);
        if ($household === null || $household->payer_person_id === $person->id || $link === null) {
            return false;
        }
        if ($this->billedHere($pluginId, $link->source_reference)) {
            return true;
        }
        $removed = $this->households->remove($household, $person);
        if ($removed instanceof Refusal) {
            throw new RecordRefused($removed);
        }
        $this->links->leaveHousehold($pluginId, $household->id, [$reference]);

        return false;
    }

    /**
     * End each household a whole run found no record to name (MIG-3), each in a transaction of its own:
     * everyone in it but its payer leaves, their places ending today, with the links of their membership
     * records to its membership; then the payer's place closes it; and its link ends. Its membership is
     * ended as a membership no record leads to. One a membership this system bills covers is listed and
     * left. One that holds a person whose record said nothing of a household is left. One that is closed
     * already has its link ended and nothing more.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function endGoneHouseholds(int $pluginId, ImportTally $tally): void
    {
        // A record that does not carry the field says nothing of a household, so its person's is not gone.
        $unsaid = [];
        foreach ($tally->placedPeople() as $entry) {
            if (! $entry['given']) {
                $unsaid[$entry['personId']] = true;
            }
        }
        foreach ($this->links->notAmong($pluginId, ImportLinkType::Household, $tally->householdsNamed()) as $link) {
            $household = Household::query()->whereKey($link->localId())->first();
            $payerId = $household?->payer_person_id;
            if ($household !== null && array_filter($this->households->getPeople($household), static fn (Person $person): bool => isset($unsaid[$person->id])) !== []) {
                continue;
            }
            if (! $this->links->canEndGone()) {
                $tally->difference(ImportTally::HOUSEHOLD_TYPE, $link->source_reference, sprintf(self::UPGRADE_PENDING, 'this household'), $payerId, new LineDetails(step: SessionImport::UNTIL_UPGRADED));

                continue;
            }
            if ($this->billedHere($pluginId, $link->source_reference)) {
                $tally->count(ImportOutcome::Unchanged);
                $tally->difference(ImportTally::HOUSEHOLD_TYPE, $link->source_reference, 'The source no longer gives this household, but a membership billed here covers it, so the import leaves it.', $payerId, new LineDetails(step: SessionImport::NOTHING_TO_DO));

                continue;
            }
            try {
                $changed = $this->connections->connection()->transaction(function () use ($pluginId, $link, $household): bool {
                    $changed = false;
                    if ($household !== null) {
                        $people = $this->households->getPeople($household);
                        foreach ($people as $person) {
                            if ($person->id === $household->payer_person_id) {
                                continue;
                            }
                            $removed = $this->households->remove($household, $person);
                            if ($removed instanceof Refusal) {
                                throw new RecordRefused($removed);
                            }
                            $this->links->leaveHousehold($pluginId, $household->id, $this->links->personReferences($pluginId, [$person->id]));
                            $changed = true;
                        }
                        if ($people !== []) {
                            $closed = $this->households->close($household);
                            if ($closed instanceof Refusal) {
                                throw new RecordRefused($closed);
                            }
                            $changed = true;
                        }
                    }
                    $this->links->end($link, ImportLinkEnd::Gone);

                    return $changed;
                });
            } catch (RecordRefused $refused) {
                $tally->refused(ImportTally::HOUSEHOLD_TYPE, $link->source_reference, $refused->refusal->message, details: new LineDetails(step: 'Correct it here'));

                continue;
            }
            $tally->count($changed ? ImportOutcome::Changed : ImportOutcome::Unchanged);
            if ($changed) {
                $tally->difference(ImportTally::HOUSEHOLD_TYPE, $link->source_reference, 'The source no longer gives this household, so everyone left it and it was closed here.', $payerId, new LineDetails(step: SessionImport::NOTHING_TO_DO));
            }
        }
    }

    /**
     * List a household the run made or changed, for an admin to look at, and each person who signs in
     * here that joined it in the run that first matched them.
     *
     * @param  ImportTally  $tally  What the run has done.
     * @param  string  $reference  The source's id for the household.
     * @param  ImportOutcome  $outcome  Made or changed.
     * @param  list<int>  $members  The people the source puts in it, by row key.
     */
    private function listChanged(ImportTally $tally, string $reference, ImportOutcome $outcome, array $members): void
    {
        $tally->difference(ImportTally::HOUSEHOLD_TYPE, $reference, $outcome === ImportOutcome::Made ? 'This household was created here to follow the source.' : 'This household was changed here to follow the source.', details: new LineDetails(step: SessionImport::NOTHING_TO_DO));
        foreach ($members as $personId) {
            if ($tally->wasMatchedWhoSignsIn($personId)) {
                $tally->difference(ImportTally::HOUSEHOLD_TYPE, $reference, 'They sign in here, were matched by email address in this run, and are now in this household.', $personId, self::personLine('Look at whether they belong in it', ImportStepPlace::Here));
            }
        }
    }

    /**
     * Whether a membership this system bills covers the household a source's id names.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $reference  The source's id for the household.
     */
    private function billedHere(int $pluginId, string $reference): bool
    {
        $link = $this->links->find($pluginId, ImportLinkType::Household, $reference);

        return $link !== null && Membership::query()->where('household_id', $link->localId())->get()
            ->contains(static fn (Membership $membership): bool => ! $membership->isInChargeElsewhere());
    }

    /**
     * Settle one household, inside a transaction: made with its payer where the source brings it for
     * the first time, its people given places, its payer changed, its leavers' places closed, and closed
     * where the source names nobody in it any more. A step that waits on another household is left for
     * the last round, and refused there.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $reference  The source's id for the household.
     * @param  array{members: list<int>, payer: ?int, leavers: list<int>, since: array<int, ?string>, firstDay: ?string}  $plan  The people the source puts in it, by row key, the one who pays where it is changed, the people who leave it, the first day the source gives for each person, and the first day of its membership.
     * @param  bool  $lastRound  Whether nothing can wait any more.
     * @return array{0: ImportOutcome, 1: bool} What came of it, and whether a step waits.
     *
     * @throws RecordRefused When the people part refuses a step, or a step that waited still cannot be made.
     */
    private function settleHousehold(int $pluginId, string $reference, array $plan, bool $lastRound): array
    {
        $outcome = ImportOutcome::Unchanged;
        $waits = false;
        $link = $this->links->find($pluginId, ImportLinkType::Household, $reference);
        $household = $link === null ? null : Household::query()->whereKey($link->localId())->first();
        $made = false;
        if ($household === null) {
            if ($plan['payer'] === null) {
                return [$outcome, false];
            }
            $created = $this->households->create(Person::query()->whereKey($plan['payer'])->firstOrFail(), $plan['since'][$plan['payer']] ?? $plan['firstDay']);
            if ($created instanceof Refusal) {
                return $this->waitOrRefuse($created, $lastRound, $outcome);
            }
            $household = $created;
            $made = true;
            $this->links->link($pluginId, ImportLinkType::Household, $reference, $household->id);
            $outcome = ImportOutcome::Made;
        } elseif ($plan['payer'] !== null && $household->payer_person_id !== $plan['payer']) {
            // Its payer changes below, which takes both payers' ledger locks, and a person's row is held
            // before then: so both are taken first, the ledger's one order ({@see Ledger}).
            $this->ledger->lockLedgersOf([], [$plan['payer'], $household->payer_person_id]);
        }
        foreach ($plan['members'] as $personId) {
            $person = Person::query()->whereKey($personId)->firstOrFail();
            if ($this->households->findForPerson($person)?->id === $household->id) {
                continue;
            }
            $added = $this->households->add($household, $person, $plan['since'][$personId] ?? ($made ? $plan['firstDay'] : null));
            if ($added instanceof Refusal) {
                [, $waits] = $this->waitOrRefuse($added, $lastRound, $outcome);

                continue;
            }
            $outcome = self::stronger($outcome, ImportOutcome::Changed);
        }
        if ($plan['payer'] !== null && $household->payer_person_id !== $plan['payer']) {
            $payer = Person::query()->whereKey($plan['payer'])->firstOrFail();
            if ($this->households->findForPerson($payer)?->id === $household->id) {
                $replaced = $household->payer_person_id;
                $changed = $this->households->changePayer($household, $payer);
                if ($changed instanceof Refusal) {
                    throw new RecordRefused($changed);
                }
                $outcome = self::stronger($outcome, ImportOutcome::Changed);
                $this->takeOutReplaced($pluginId, $household, $replaced);
            }
        }
        $payerLeaves = false;
        foreach ($plan['leavers'] as $personId) {
            $person = Person::query()->whereKey($personId)->firstOrFail();
            if ($this->households->findForPerson($person)?->id !== $household->id) {
                continue;
            }
            if ($household->payer_person_id === $person->id) {
                if ($plan['members'] === []) {
                    // The source names nobody in it: everyone else leaves first, and the payer closes it.
                    $payerLeaves = true;

                    continue;
                }
                if (! $lastRound) {
                    $waits = true;

                    continue;
                }
            }
            $removed = $this->households->remove($household, $person);
            if ($removed instanceof Refusal) {
                throw new RecordRefused($removed);
            }
            $this->links->leaveHousehold($pluginId, $household->id, $this->links->personReferences($pluginId, [$person->id]));
            $outcome = self::stronger($outcome, ImportOutcome::Changed);
        }
        if ($payerLeaves) {
            $closed = $this->households->close($household);
            if ($closed instanceof Refusal) {
                throw new RecordRefused($closed);
            }
            $outcome = self::stronger($outcome, ImportOutcome::Changed);
        }

        return [$outcome, $waits];
    }

    /**
     * Take out of a household the payer a run has just replaced where no record of the source leads to
     * them any more, as after their link was undone (MIG-3): nothing else would, since a run moves only
     * the people it places.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  Household  $household  The household, with its new payer.
     * @param  int  $replaced  The row key of the payer replaced.
     *
     * @throws RecordRefused When the people part refuses it.
     */
    private function takeOutReplaced(int $pluginId, Household $household, int $replaced): void
    {
        if ($this->links->isLinked($pluginId, ImportLinkType::Person, $replaced)) {
            return;
        }
        $person = Person::query()->whereKey($replaced)->first();
        if ($person === null || $person->merged_into_person_id !== null || $this->households->findForPerson($person)?->id !== $household->id) {
            return;
        }
        $removed = $this->households->remove($household, $person);
        if ($removed instanceof Refusal) {
            throw new RecordRefused($removed);
        }
    }

    /**
     * A step the people part refused because the person is in another household waits for the last
     * round, where it is refused; any other refusal is refused at once.
     *
     * @param  Refusal  $refusal  The people part's answer.
     * @param  bool  $lastRound  Whether nothing can wait any more.
     * @param  ImportOutcome  $outcome  What came of the household so far.
     * @return array{0: ImportOutcome, 1: true}
     *
     * @throws RecordRefused When it cannot wait.
     */
    private function waitOrRefuse(Refusal $refusal, bool $lastRound, ImportOutcome $outcome): array
    {
        if ($lastRound || $refusal->code !== RefusalCode::HouseholdConflict) {
            throw new RecordRefused($refusal);
        }

        return [$outcome, true];
    }

    /**
     * The outcome that says more of two: refused, then made, then changed, then unchanged.
     *
     * @param  ImportOutcome  $one  One.
     * @param  ImportOutcome  $other  The other.
     */
    private static function stronger(ImportOutcome $one, ImportOutcome $other): ImportOutcome
    {
        $rank = static fn (ImportOutcome $outcome): int => match ($outcome) {
            ImportOutcome::Refused => 4,
            ImportOutcome::Made => 3,
            ImportOutcome::Changed => 2,
            ImportOutcome::Unchanged, ImportOutcome::Unplaced => 1,
        };

        return $rank($other) > $rank($one) ? $other : $one;
    }

    /**
     * Write what the source gives that differs here, and say whether anything was written. The source's one
     * name is the legal name, and the display name follows it while the two were the same (MEM-13). A legal
     * name an ID check has accepted is never changed: a name that differs from it is listed as a difference,
     * for an admin to correct where the source is right. An email the
     * source gives that is stored here already, typed and unconfirmed, is marked confirmed (MIG-4).
     * Where the source's address is another one, the person's chat account matches, found by the address
     * before, are untied in the same transaction.
     *
     * @param  Person  $person  The person.
     * @param  ImportedPerson  $imported  What the source gives.
     * @param  ImportTally  $tally  Where a locked name that differs is listed.
     */
    private function bringUpToDate(Person $person, ImportedPerson $imported, ImportTally $tally): bool
    {
        $written = false;
        if ($person->legal_name !== $imported->name) {
            $named = $this->people->setLegalName($person, $imported->name);
            if ($named instanceof Refusal) {
                $tally->difference(ImportType::People->value, $imported->externalId, 'Their name at the source differs from the legal name an ID check accepted here, so the import leaves the legal name.', $person->id, self::personLine(SessionImport::NOTHING_TO_DO, null, [['field' => 'legalName', 'source' => null, 'here' => null]]));
            } else {
                $person = $named;
                $written = true;
            }
        }
        if ($imported->dateOfBirth !== null && $person->date_of_birth !== $imported->dateOfBirth) {
            $person = $this->people->correctDateOfBirth($person, self::dayOf($imported->dateOfBirth));
            $written = true;
        }
        $email = $this->people->getMessageEmail($person);
        $changesEmail = $imported->email !== null && ($email?->value !== $imported->email || $email->confirmed_at === null);
        if ($imported->email !== null && $email !== null && mb_strtolower($email->value) !== mb_strtolower($imported->email)) {
            // The address a match was found by changes, so the match goes and the run asks by the new one (MIG-3).
            $this->chatAccounts->forgetMatches($person);
        }
        $changesPhone = $imported->phone !== null && $this->people->getPhone($person)?->value !== $imported->phone;
        if ($changesEmail || $changesPhone) {
            $this->people->updateDetails($person, new UpdateDetailsRequest(
                changesEmail: $changesEmail,
                email: $imported->email,
                changesPhone: $changesPhone,
                phone: $imported->phone,
                emailConfirmed: true,
            ));
            $written = true;
        }

        return $written;
    }

    /**
     * The people on record a person with no link could be, among those who stand and are not linked from
     * this source: by an email address known to be theirs, or by name and day of birth where the source
     * gives no email address.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportedPerson  $imported  The person.
     * @return list<Person>|string The candidates; why the record matches nobody and is not placed, where
     *                             its address is on record but not known to be one person's.
     */
    private function candidates(int $pluginId, ImportedPerson $imported): array|string
    {
        if ($imported->email !== null) {
            return $this->byEmail($pluginId, $imported->email);
        }
        if ($imported->dateOfBirth === null) {
            return [];
        }
        $query = Person::query()->whereRaw('(lower(btrim(display_name)) = lower(btrim(?)) OR lower(btrim(legal_name)) = lower(btrim(?)))', [$imported->name, $imported->name])->where('date_of_birth', $imported->dateOfBirth);
        $candidates = [];
        foreach ($query->whereNull('merged_into_person_id')->orderBy('id')->get() as $person) {
            if (! $this->links->isLinked($pluginId, ImportLinkType::Person, $person->id)) {
                $candidates[] = $person;
            }
        }

        return $candidates;
    }

    /**
     * The person an email address is known to belong to (MIG-3): the one person here who holds it, by
     * their sign-in address or as the address of a person an import source is in charge of, which an
     * import brought. An address a person typed for their own messages matches nobody, confirmed or not. Held by nobody, the record matches nobody and is made; held by one person who is
     * already linked from this source, it is made beside them, as another person of the source who
     * shares the address.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $email  The address the source gives.
     * @return list<Person>|string The one candidate or none; why it matches nobody where it is held but
     *                             not known to be one person's.
     */
    private function byEmail(int $pluginId, string $email): array|string
    {
        $points = ContactPoint::query()->where('type', ContactPointType::Email->value)->whereRaw('lower(value) = lower(?)', [$email])
            ->whereIn('person_id', Person::query()->select('id')->whereNull('merged_into_person_id'))->orderBy('id')->get();
        $holders = array_values(array_unique(array_map(static fn (ContactPoint $point): int => $point->person_id, $points->all())));
        if ($holders === []) {
            return [];
        }
        if (count($holders) > 1) {
            return 'Their email address is held by '.count($holders).' people here, so it is not known to be one person\'s.';
        }
        $person = Person::query()->whereKey($holders[0])->firstOrFail();
        if ($this->links->isLinked($pluginId, ImportLinkType::Person, $person->id)) {
            return [];
        }
        // A typed address confirmed by its link shows only that its owner reads mail there, so it matches nobody (MIG-3, SEC-14).
        $known = $points->contains(static fn (ContactPoint $point): bool => $point->for_sign_in) || $this->charge->isManagedExternally($person);

        return $known ? [$person] : 'Their email address is on record here but is not known to be that person\'s: it is not their sign-in address, and it was not imported.';
    }

    /**
     * Give a person brought the address the source gives as the one they sign in with (MIG-4), where they
     * have none: "forgot password" then finds them as it finds anyone. The point the import wrote is
     * confirmed already and stays so, and an existing sign-in address is never moved (MEM-21). An
     * address another person here signs in with is left for messages alone and listed, for an admin to
     * give a sign-in after a photo ID check.
     *
     * @param  ImportedPerson  $imported  What the source gives.
     * @param  Person  $person  The person here.
     * @param  ImportTally  $tally  What the run has done.
     * @return bool Whether a sign-in address was given.
     */
    private function giveSignInAddress(ImportedPerson $imported, Person $person, ImportTally $tally): bool
    {
        if ($imported->email === null || $this->signIns->findForPerson($person) !== null) {
            return false;
        }
        if ($this->signIns->setFirstAddress($person, $imported->email) === SignInAddressResult::Taken) {
            $tally->difference(ImportType::People->value, $imported->externalId, 'Their email address is the sign-in address of someone else here, so it is kept for their messages alone.', $person->id, self::personLine('Give them a sign-in at the door, after a photo ID check', ImportStepPlace::Here));

            return false;
        }

        return true;
    }

    /**
     * Tie the person to the chat account the record names, where it names one and the source's accounts
     * are at a transport here, and say whether anything was written. What keeps it from being tied is
     * listed with the record.
     *
     * @param  ImportedPerson  $imported  What the source gives.
     * @param  Person  $person  The person here.
     * @param  ImportLink  $link  The link of the person's record.
     * @param  ?InstalledPlugin  $transport  The chat transport; null for none.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function tieChatAccount(ImportedPerson $imported, Person $person, ImportLink $link, ?InstalledPlugin $transport, ImportTally $tally): bool
    {
        if ($imported->chatAccount === null) {
            return false;
        }
        if ($transport === null) {
            // No transport: the setting names none for the source and none or several that carry chat are in use, so nothing is tied, and the comparison shows it.
            $tally->chatAccount(false);

            return false;
        }
        [$tied, $written, $difference] = $this->chatAccounts->tie($person, $transport, $imported->chatAccount, $link);
        $tally->chatAccount($tied);
        if ($difference !== null) {
            $tally->difference(ImportType::People->value, $imported->externalId, $difference, $person->id, self::personLine(SessionImport::NOTHING_TO_DO));
        }

        return $written;
    }

    /**
     * Note the household the source puts a person in, or that it puts them in none, to be placed once
     * every person is; two records of one person that disagree are listed, and move them nowhere.
     *
     * @param  string  $sourceName  The source's name, where a record is corrected.
     * @param  ImportedPerson  $imported  What the source gives.
     * @param  Person  $person  The person here.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function noteHousehold(string $sourceName, ImportedPerson $imported, Person $person, ImportTally $tally): void
    {
        if (! $tally->household($imported->householdReference, $imported->externalId, $person->id, $imported->paysForHousehold, $imported->householdGiven, $imported->householdSince)) {
            $tally->difference(ImportType::People->value, $imported->externalId, 'They came from two of the source\'s records, which put them in different households, so neither moves them.', $person->id, self::personLine("Correct one of the records at {$sourceName}", ImportStepPlace::Source));
        }
    }

    /**
     * What a line about a person here says beside its reason: the person is its record, named by the line's person.
     *
     * @param  string  $step  What settles it.
     * @param  ?ImportStepPlace  $stepAt  Where.
     * @param  list<array{field: string, source: ?string, here: ?string}>  $differences  The fields that differ.
     */
    public static function personLine(string $step, ?ImportStepPlace $stepAt = null, array $differences = []): LineDetails
    {
        return new LineDetails(recordType: PluginReferenceType::Person, step: $step, stepAt: $stepAt, differences: $differences);
    }

    /**
     * A day as the people part takes it.
     *
     * @param  ?string  $day  The day, `Y-m-d`.
     */
    private static function dayOf(?string $day): ?\DateTimeImmutable
    {
        if ($day === null) {
            return null;
        }
        $moment = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone('UTC'));

        return $moment === false ? null : $moment;
    }
}
