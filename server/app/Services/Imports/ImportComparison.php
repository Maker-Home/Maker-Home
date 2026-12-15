<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\People\HouseholdRepository;
use App\Enums\BillingSwitch\SourceRollWanted;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\ImportType;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\MembershipStatus;
use App\Models\Imports\ImportLink;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\BillingSwitch\SourceRoll;
use App\Services\Memberships\MembershipPlans;
use App\Services\Memberships\MembershipStatusService;
use App\Support\Imports\ImportTally;
use Psr\Clock\ClockInterface;

/**
 * A run's comparison with its source (docs/design.md MIG-3, MIG-6): counts by type on both sides, so a
 * person can accept the mirror, read as the run ends, before a dry run's work is undone, so a dry run
 * compares what a real one would leave.
 *
 * For each type the mirror holds: how many distinct records the source gave, against how many of them are linked
 * here; for a whole run, also how many linked here the source no longer gave. Where its people carry
 * chat accounts, how many did against how many of those people are tied to theirs here; where they name
 * access cards, how many cards they named against how many of those their person holds here, counted and
 * never a number; where they name legacy
 * subscriptions, how many did against how many of those are recorded here for their person. For memberships, the same
 * by each plan the source's plans map to, and, where the source gives a status, the memberships of
 * each plan and status at the source against those here whose status, derived now, is the same; a
 * refresh of one person counts by type alone, since by plan and by status its lines would give that
 * one person's plan and status beside their id, which are fields of their account (SEC-10). A
 * line whose two figures differ is a difference that matters; the records the run could not place are
 * listed apart. So that a line that differs names its records, each membership whose status here is
 * not the one the source gives, and each record linked here that a whole run did not find at the source,
 * is listed beside them as a difference, by the person here it is about (MIG-3, ruling 8). A line about
 * a status names the person the source's record is about and says only that it differs, since status
 * is a field of that person's account that the line's readers may not see (SEC-10). A membership is
 * counted and listed as gone only when no record read leads to it (R251).
 *
 * For a whole run of a source that reads sessions, sessions are a type like the others, and one more line
 * counts the sessions that wait for a read in full that the run did not make, where they are read as
 * outlines (MIG-6); one counts the programs the run made from the source's events (MIG-2); one for each tag
 * that marks an event of type Event counts the linked events of type Event read that carry it, one those whose title
 * the setting lists as marking an event of type Event, and one those that carry no tag; and two more count the linked events of type Event whose titles match more than one program the import
 * did not make, or hold a program's name beside other words, each of which is listed by the session. A session is listed as gone by
 * nobody, since it is no person's. Three more compare the registrations of the sessions read, none listed
 * record by record: how many the source says are registered, summed, against the live registrations here
 * that the source's links name; the live registrations of those sessions made here, which no link names; and
 * how many the source says were checked in, summed, against the people checked in here
 * ({@see ImportedRegistrations::figures()}).
 *
 * For a whole run of a source whose people are in groups, one line for each group: how many people are in
 * it, against how many of them hold here the certifications it stands for, and whether it stands for any,
 * is marked as no certification, stands for certifications all deleted, or is not named (CERT-12). Where the source reads groups and its own
 * settings left them unread, one line counts the people read whose groups were not, against none. Where the
 * people carry chat accounts and the setting names no chat transport for the source, and none or two or more
 * that carry chat are in use, one line counts them against none (SLK-2).
 *
 * The memberships counted, by type, by plan and by status, are the records the source has in force, and
 * the source's status is read only for those. The records it keeps switched off are one line of their
 * own, for a whole run: how many the source gives against how many of them still stand good or in grace
 * here, each of which is listed as a difference by its person (the ruling on who is a member).
 *
 * For a membership this system bills, the billing switch's roll decides instead (MIG-42): a record the
 * source keeps switched off is a difference only where the roll wants its person in force there, and a
 * record in force only where the roll wants its person not in force there. It decides nothing of them
 * itself.
 */
final readonly class ImportComparison
{
    /** The line that counts the sessions that wait for a read in full, never listed one by one. */
    public const string EVENTS_TO_BRING = 'events still to bring';

    /** The line that counts the programs a run made from the source's events. */
    public const string PROGRAMS_MADE = 'programs made';

    /** The line that counts the linked events of type Event a run read whose title the setting lists as marking an event of type Event. */
    public const string TYPE_EVENTS_BY_TITLE = 'events of type Event by their title';

    /** The line that counts the linked events of type Event a run read that carry no tag. */
    public const string TYPE_EVENTS_UNTAGGED = 'events of type Event with no tag';

    /** The line that counts the linked events of type Event a run read whose titles match more than one program the import did not make. */
    public const string EVENTS_MATCHING_MANY_PROGRAMS = 'events matching more than one program';

    /** The line that counts the linked events of type Event a run read whose titles match no program whole but hold a program's name. */
    public const string EVENTS_HOLDING_A_PROGRAM_NAME = "events whose title holds a program's name";

    /** The line of the chat transports in use where the setting names none for the source and none was taken, since there is not one. */
    public const string CHAT_TRANSPORTS_UNNAMED = "chat transports in use for the source's accounts, none named";

    /** The line of the people read whose groups the source does not read, by its own settings, so no certification is brought. */
    public const string GROUPS_UNREAD = 'people whose groups the source does not read, so no certification is brought';

    /**
     * @param  ImportLinks  $links  The links.
     * @param  MembershipStatusService  $statuses  Each membership's status now.
     * @param  ClockInterface  $clock  The time now.
     * @param  HouseholdRepository  $households  The household a gone person is still in.
     * @param  MembershipPlans  $plans  The plan each membership is on today.
     * @param  SourceRoll  $roll  What the source should show of each membership billed here.
     * @param  ImportedRegistrations  $registrations  What is counted here of the registrations of the sessions read.
     */
    public function __construct(
        private ImportLinks $links,
        private MembershipStatusService $statuses,
        private ClockInterface $clock,
        private HouseholdRepository $households,
        private MembershipPlans $plans,
        private SourceRoll $roll,
        private ImportedRegistrations $registrations,
    ) {}

    /**
     * The comparison's lines, in order.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportTally  $tally  What the run read and did.
     * @param  bool  $wholeRun  Whether the run read the whole source, not one person.
     * @return list<array{measure: string, source: int, here: int}>
     */
    public function rows(int $pluginId, ImportTally $tally, bool $wholeRun): array
    {
        $rows = [];
        $types = [
            [ImportLinkType::Person, $tally->readOf(ImportType::People)],
            [ImportLinkType::Household, $tally->householdsNamed()],
            [ImportLinkType::Membership, $tally->readOf(ImportType::Memberships)],
            ...($tally->readSessions() ? [[ImportLinkType::Event, $tally->readOf(ImportType::Events)]] : []),
        ];
        $switchedOff = $tally->switchedOffReferences();
        foreach ($types as [$linkType, $read]) {
            // The memberships counted are the records in force; those the source has switched off have a line of their own.
            $counted = $linkType === ImportLinkType::Membership ? array_values(array_diff($read, $switchedOff)) : $read;
            $rows[] = ['measure' => self::typeName($linkType), 'source' => count(array_unique($counted)), 'here' => $this->links->countLinked($pluginId, $linkType, $counted)];
            if ($wholeRun) {
                $gone = $this->links->notAmong($pluginId, $linkType, $read);
                if ($linkType === ImportLinkType::Membership) {
                    $gone = $this->stillLedTo($pluginId, $gone, $read);
                }
                $rows[] = ['measure' => self::typeName($linkType).' here that the source no longer gives', 'source' => 0, 'here' => count($gone)];
                $this->listGone($pluginId, $linkType, $gone, $tally);
            }
            if ($linkType === ImportLinkType::Event && $tally->sessionsToBring() !== null) {
                $rows[] = ['measure' => self::EVENTS_TO_BRING, 'source' => $tally->sessionsToBring(), 'here' => 0];
            }
            if ($linkType === ImportLinkType::Event) {
                $rows[] = ['measure' => self::PROGRAMS_MADE, 'source' => $tally->made()['programs'], 'here' => 0];
                $general = $tally->typeEvents();
                foreach ($general['byTag'] as $tag => $count) {
                    $rows[] = ['measure' => self::typeEventsTagged((string) $tag), 'source' => $count, 'here' => 0];
                }
                if ($general['byTitle'] > 0) {
                    $rows[] = ['measure' => self::TYPE_EVENTS_BY_TITLE, 'source' => $general['byTitle'], 'here' => 0];
                }
                if ($general['untagged'] > 0) {
                    $rows[] = ['measure' => self::TYPE_EVENTS_UNTAGGED, 'source' => $general['untagged'], 'here' => 0];
                }
                $matches = $tally->programMatches();
                $rows[] = ['measure' => self::EVENTS_MATCHING_MANY_PROGRAMS, 'source' => $matches['many'], 'here' => 0];
                $rows[] = ['measure' => self::EVENTS_HOLDING_A_PROGRAM_NAME, 'source' => $matches['holdsName'], 'here' => 0];
                $atSource = $tally->sessionCountsAtSource();
                $here = $this->registrations->figures($pluginId, array_values(array_unique($read)));
                $rows[] = ['measure' => ImportedRegistrations::COMPARED, 'source' => $atSource['registered'], 'here' => $here['linked']];
                $rows[] = ['measure' => ImportedRegistrations::MADE_HERE, 'source' => 0, 'here' => $here['madeHere']];
                $rows[] = ['measure' => ImportedRegistrations::CHECKED_IN, 'source' => $atSource['checkedIn'], 'here' => $here['checkedIn']];
            }
        }

        $chat = $tally->chatAccounts();
        if ($chat['read'] > 0) {
            $rows[] = ['measure' => 'chat accounts', 'source' => $chat['read'], 'here' => $chat['tied']];
            $transports = $tally->unnamedChatTransports();
            if ($transports !== null) {
                $rows[] = ['measure' => self::CHAT_TRANSPORTS_UNNAMED, 'source' => $transports, 'here' => 0];
            }
        }
        if ($tally->whyGroupsUnread() !== null) {
            $rows[] = ['measure' => self::GROUPS_UNREAD, 'source' => count(array_unique($tally->readOf(ImportType::People))), 'here' => 0];
        }
        $cards = $tally->accessCards();
        if ($cards['read'] > 0) {
            $rows[] = ['measure' => 'access cards', 'source' => $cards['read'], 'here' => $cards['held']];
        }
        $subscriptions = $tally->legacySubscriptions();
        if ($subscriptions['read'] > 0) {
            $rows[] = ['measure' => 'legacy subscriptions', 'source' => $subscriptions['read'], 'here' => $subscriptions['recorded']];
        }

        // A refresh counts one person, so its lines by plan, by status and by group would say that person's plan, status and certifications (SEC-10).
        return $wholeRun ? [...$rows, ...$this->byPlan($pluginId, $tally), ...$this->switchedOff($pluginId, $tally), ...self::byGroup($tally)] : $rows;
    }

    /**
     * A line for each group of the source (CERT-12): its name, how many people the records read put in it,
     * and whether it stands for certifications, by the map or by the one a run made, is marked as no
     * certification, or is not named; against, for a group that stands for some, how many of them hold here
     * every certification it stands for, and none for any other.
     *
     * @param  ImportTally  $tally  What the run read.
     * @return list<array{measure: string, source: int, here: int}>
     */
    private static function byGroup(ImportTally $tally): array
    {
        return array_map(static fn (array $group): array => [
            'measure' => match (true) {
                $group['mapped'] => "people in the group {$group['name']}, against those of them holding its certifications here",
                $group['notACertification'] => "people in the group {$group['name']}, which is not a certification",
                $group['deleted'] => "people in the group {$group['name']}, whose certifications here are deleted",
                default => "people in the group {$group['name']}, which the certification map does not name",
            },
            'source' => $group['source'],
            'here' => $group['here'],
        ], $tally->groups());
    }

    /**
     * The line of the records of memberships the source has switched off: how many it gives, against how
     * many of them are linked to a membership here that still stands good or in grace, which should be
     * none; each that does is listed as a difference by the person the source's record is of, saying only
     * that it differs (SEC-10). A membership billed here counts and is listed only where the roll wants it
     * in force there. None where the source switched none off.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportTally  $tally  What the run read.
     * @return list<array{measure: string, source: int, here: int}>
     */
    private function switchedOff(int $pluginId, ImportTally $tally): array
    {
        $off = array_values(array_filter($tally->memberships(), static fn (array $one): bool => ! $one['inForce']));
        if ($off === []) {
            return [];
        }
        $membershipIds = array_values(array_unique(array_filter(array_map(static fn (array $one): ?int => $one['membershipId'], $off), static fn (?int $id): bool => $id !== null)));
        /** @var list<Membership> $memberships */
        $memberships = array_values(Membership::query()->whereIn('id', $membershipIds)->get()->all());
        $statuses = $this->statuses->getMembershipStatusesAt($memberships, \DateTimeImmutable::createFromInterface($this->clock->now()));
        $wanted = $this->wantedHere($memberships);
        $recordPeople = $this->recordPeople($pluginId, array_values(array_filter(array_map(static fn (array $one): ?string => $one['personReference'], $off), static fn (?string $reference): bool => $reference !== null)));
        $held = 0;
        foreach ($off as $one) {
            $status = $one['membershipId'] === null ? null : ($statuses[$one['membershipId']] ?? null);
            $differs = $one['membershipId'] !== null && array_key_exists($one['membershipId'], $wanted)
                ? self::wantsOf($wanted[$one['membershipId']], $recordPeople[$one['personReference'] ?? ''] ?? null, true)
                : $status === MembershipStatus::Good || $status === MembershipStatus::Grace;
            if ($differs) {
                $held++;
                $tally->difference(ImportType::Memberships->value, $one['reference'], 'The source has disabled it, and its status here does not say so.', $recordPeople[$one['personReference'] ?? ''] ?? null);
            }
        }

        return [['measure' => 'memberships the source has disabled, against those of them good or in grace here', 'source' => count($off), 'here' => $held]];
    }

    /**
     * The memberships by plan, and by plan and status where the source gives one. A membership billed
     * here is listed as a difference not by its status but only where the roll wants it not in force
     * there.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportTally  $tally  What the run read.
     * @return list<array{measure: string, source: int, here: int}>
     */
    private function byPlan(int $pluginId, ImportTally $tally): array
    {
        // Memberships are the records in force, and the source's status is read only for those.
        $read = array_values(array_filter($tally->memberships(), static fn (array $one): bool => $one['inForce']));
        $membershipIds = array_values(array_filter(array_map(static fn (array $one): ?int => $one['membershipId'], $read), static fn (?int $id): bool => $id !== null));
        /** @var list<Membership> $memberships */
        $memberships = array_values(Membership::query()->whereIn('id', $membershipIds)->get()->all());
        $onPlan = $this->plans->keysOn($memberships, $this->plans->today());
        // The plans the source's plans map to, and the plans of the memberships linked here, so a plan changed at the source shows on both lines.
        $planIds = array_values(array_unique([
            ...array_filter(array_map(static fn (array $one): ?int => $one['planId'], $read), static fn (?int $id): bool => $id !== null),
            ...array_values($onPlan),
        ]));
        if ($planIds === []) {
            return [];
        }
        $plans = Plan::query()->whereIn('id', $planIds)->orderBy('name')->orderBy('id')->get();
        $statuses = $this->statuses->getMembershipStatusesAt($memberships, \DateTimeImmutable::createFromInterface($this->clock->now()));
        $wanted = $this->wantedHere($memberships);
        $recordPeople = $this->recordPeople($pluginId, array_values(array_filter(array_map(static fn (array $one): ?string => $one['personReference'], $read), static fn (?string $reference): bool => $reference !== null)));
        foreach ($read as $one) {
            if ($one['membershipId'] !== null && array_key_exists($one['membershipId'], $wanted) && self::wantsOf($wanted[$one['membershipId']], $recordPeople[$one['personReference'] ?? ''] ?? null, false)) {
                $tally->difference(ImportType::Memberships->value, $one['reference'], 'The source has it in force, and here its person does not stand good or in grace.', $recordPeople[$one['personReference'] ?? ''] ?? null);
            }
        }

        $rows = [];
        foreach ($plans as $plan) {
            $source = 0;
            $here = 0;
            $byStatus = [];
            foreach ($read as $one) {
                $linkedHere = $one['membershipId'] !== null && ($onPlan[$one['membershipId']] ?? null) === $plan->id;
                if ($one['planId'] !== $plan->id && ! $linkedHere) {
                    continue;
                }
                $source += $one['planId'] === $plan->id ? 1 : 0;
                $here += $linkedHere ? 1 : 0;
                if ($one['status'] !== null) {
                    $byStatus[$one['status']->value] ??= ['source' => 0, 'here' => 0];
                    $byStatus[$one['status']->value]['source'] += $one['planId'] === $plan->id ? 1 : 0;
                    $hereStatus = $linkedHere ? ($statuses[$one['membershipId']] ?? null) : null;
                    if ($hereStatus === $one['status']) {
                        $byStatus[$one['status']->value]['here']++;
                    } elseif ($hereStatus !== null && $one['planId'] === $plan->id && ! array_key_exists((int) $one['membershipId'], $wanted)) {
                        // Status is a field of the person's account, so the line names who it is about and says no more (SEC-10).
                        $tally->difference(ImportType::Memberships->value, $one['reference'], 'Its status here is not the one the source gives it.', $recordPeople[$one['personReference'] ?? ''] ?? null);
                    }
                }
            }
            $rows[] = ['measure' => "memberships on {$plan->name}", 'source' => $source, 'here' => $here];
            foreach (MembershipStatus::cases() as $status) {
                if (isset($byStatus[$status->value])) {
                    $rows[] = ['measure' => "memberships on {$plan->name} that are {$status->value}", 'source' => $byStatus[$status->value]['source'], 'here' => $byStatus[$status->value]['here']];
                }
            }
        }

        return $rows;
    }

    /**
     * What the roll wants the source to show of each person some memberships billed here cover, by the
     * memberships' row keys and then the people's; every membership billed here is there, and one the
     * source bills is left out.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<int, array<int, SourceRollWanted>>
     */
    private function wantedHere(array $memberships): array
    {
        $here = array_values(array_filter($memberships, static fn (Membership $membership): bool => $membership->billed_by === MembershipBiller::Here));
        $wanted = array_fill_keys(array_map(static fn (Membership $membership): int => $membership->id, $here), []);
        foreach ($this->roll->of($here) as $entry) {
            $wanted[$entry->membership->id][$entry->person->id] = $entry->details->wanted;
        }

        return $wanted;
    }

    /**
     * Whether the roll wants a record of a membership billed here in force there, or not in force there,
     * as asked: by what it wants of the person the record is of; for a record of nobody it judges, as of
     * one record for a whole household, in force where it wants anyone in force, and not in force where
     * it wants nobody in force.
     *
     * @param  array<int, SourceRollWanted>  $wanted  What the roll wants of each person the membership covers, by their row keys.
     * @param  ?int  $personKey  The person here the record is of; null for none known.
     * @param  bool  $inForce  Whether the question is in force there, rather than not in force.
     */
    private static function wantsOf(array $wanted, ?int $personKey, bool $inForce): bool
    {
        $theirs = $personKey !== null && isset($wanted[$personKey]) ? [$wanted[$personKey]] : array_values($wanted);
        $anyInForce = array_filter($theirs, static fn (SourceRollWanted $one): bool => $one !== SourceRollWanted::NotInForce) !== [];

        return $inForce ? $anyInForce : $theirs !== [] && ! $anyInForce;
    }

    /**
     * The people here that some source records of people are linked to, by the source's id.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  list<string>  $references  The source's ids for the people.
     * @return array<string, int> The people's row keys.
     */
    private function recordPeople(int $pluginId, array $references): array
    {
        $people = [];
        foreach (array_values(array_unique($references)) as $reference) {
            $link = $this->links->find($pluginId, ImportLinkType::Person, $reference);
            if ($link !== null) {
                $people[$reference] = $link->localId();
            }
        }

        return $people;
    }

    /**
     * Of the links of memberships the source no longer gave, those whose membership no record read in
     * the run leads to (R251): a household's membership that one member's record no longer leads to is
     * still given by the others'.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  list<ImportLink>  $gone  The links the source no longer gave.
     * @param  list<string>  $read  The source's ids it gave.
     * @return list<ImportLink>
     */
    private function stillLedTo(int $pluginId, array $gone, array $read): array
    {
        $ledTo = [];
        foreach ($this->links->toMemberships($pluginId, array_values(array_unique(array_map(static fn (ImportLink $link): int => $link->localId(), $gone)))) as $link) {
            if (in_array($link->source_reference, $read, true)) {
                $ledTo[$link->localId()] = true;
            }
        }

        return array_values(array_filter($gone, static fn (ImportLink $link): bool => ! isset($ledTo[$link->localId()])));
    }

    /**
     * List each record linked here that the source no longer gave in a whole run that read it to the
     * end, for an admin to settle: the import ends nothing by itself (R117). A person's record is listed
     * by that person, one person's membership by its holder, and a household's, or its membership, by who
     * pays for it now. A membership the run ended because its holder moved to another plan at the source
     * is listed where it was ended, not again here.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportLinkType  $type  The type.
     * @param  list<ImportLink>  $gone  The links the source no longer gave, and no record read leads to.
     * @param  ImportTally  $tally  What the run did.
     */
    private function listGone(int $pluginId, ImportLinkType $type, array $gone, ImportTally $tally): void
    {
        $listedAs = match ($type) {
            ImportLinkType::Person => ImportType::People->value,
            ImportLinkType::Household => ImportTally::HOUSEHOLD_TYPE,
            ImportLinkType::Membership => ImportType::Memberships->value,
            ImportLinkType::Event => ImportType::Events->value,
            ImportLinkType::Registration => ImportedRegistrations::LINE_TYPE,
            ImportLinkType::Certification => ImportTally::GROUP_TYPE,
            ImportLinkType::Plan => ImportTally::PLAN_TYPE,
            ImportLinkType::Program => ImportTally::PROGRAM_TYPE,
        };
        $payers = Household::query()->whereKey(array_values(array_filter(array_map(static fn (ImportLink $link): ?int => $link->household_id, $gone))))->pluck('payer_person_id', 'id')->all();
        $memberships = $type === ImportLinkType::Membership ? Membership::query()->whereKey(array_map(static fn (ImportLink $link): ?int => $link->membership_id, $gone))->get()->keyBy('id') : collect();
        $households = Household::query()->whereKey($memberships->pluck('household_id')->filter()->all())->pluck('payer_person_id', 'id')->all();
        foreach ($gone as $link) {
            if ($type === ImportLinkType::Membership && $tally->wasEnded($link->localId())) {
                continue;
            }
            $membership = $memberships[$link->localId()] ?? null;
            $personId = match ($type) {
                ImportLinkType::Person => $link->person_id,
                ImportLinkType::Household => $payers[$link->localId()] ?? null,
                ImportLinkType::Membership => $membership === null ? null : ($membership->household_id === null ? $membership->person_id : ($households[$membership->household_id] ?? null)),
                ImportLinkType::Event, ImportLinkType::Registration, ImportLinkType::Certification, ImportLinkType::Plan, ImportLinkType::Program => null,
            };
            $tally->gone($listedAs, $link->source_reference, 'The source no longer gives it; the import ends nothing here for it, so it waits for an admin to settle.'.($type === ImportLinkType::Person ? $this->householdWords($pluginId, $link) : ''), is_int($personId) ? $personId : null);
        }
    }

    /**
     * What a gone person's line adds where they are still in a household the source brought, which
     * settling their record takes them out of, unless they pay for it (R117); nothing where another live
     * record of the source leads to them, as for a person merged from two, since that record keeps them
     * where it puts them and settling this one changes nothing of it (MEM-14).
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportLink  $link  The link of the person's record.
     */
    private function householdWords(int $pluginId, ImportLink $link): string
    {
        $person = Person::query()->whereKey($link->localId())->first();
        $household = $person === null ? null : $this->households->findForPerson($person);
        if ($person === null || $household === null || ! $this->links->isLinked($pluginId, ImportLinkType::Household, $household->id)) {
            return '';
        }
        if ($this->links->personReferences($pluginId, [$person->id]) !== [$link->source_reference]) {
            return '';
        }

        return $household->payer_person_id === $person->id
            ? ' They still pay for a household the source brought, so their record is settled once someone else pays for it.'
            : ' They are still in a household the source brought, and settling their record takes them out of it.';
    }

    /**
     * The line that counts the linked events of type Event a run read that carry a tag marking an event of type Event.
     *
     * @param  string  $tag  The tag, as the setting has it.
     */
    public static function typeEventsTagged(string $tag): string
    {
        return "events of type Event tagged {$tag}";
    }

    /**
     * How a type is named in a line.
     *
     * @param  ImportLinkType  $type  The type.
     */
    private static function typeName(ImportLinkType $type): string
    {
        return match ($type) {
            ImportLinkType::Person => 'people',
            ImportLinkType::Household => 'households',
            ImportLinkType::Membership => 'memberships',
            ImportLinkType::Event => 'events',
            ImportLinkType::Registration => ImportedRegistrations::COMPARED,
            ImportLinkType::Certification => 'certifications made from groups',
            ImportLinkType::Plan => 'plans made from plans of the source',
            ImportLinkType::Program => 'programs made from sessions of the source',
        };
    }
}
