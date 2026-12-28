<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Enums\Imports\ImportOutcome;
use App\Enums\Imports\ImportStepPlace;
use App\Enums\Integrations\ImportType;
use App\Enums\Integrations\PluginReferenceType;
use App\Enums\Memberships\MembershipStatus;

/**
 * What one run has done so far (MIG-3): how many records came to each outcome, what it
 * could not place and why, with the differences it found in records it did place and the records it was
 * refused writing, each line naming the person here it is about where there is one, and, where its writer says,
 * the record's name and moment, the record here, the step that settles it and the fields that differ, how many people it
 * made look like someone on record, every source id it read of each type, the household the source puts
 * each person placed in, or none, or whether the record said nothing of one, the chat accounts its
 * people carried, how many access cards they named and hold (never a card's number), the groups they are in at the source, and what the comparison needs of each membership. It is kept in memory for the run and
 * written to the run's rows as the run ends, so a dry run, whose work is undone, still reports it whole.
 */
final class ImportTally
{
    /** The type a household is listed under when it cannot be placed. */
    public const string HOUSEHOLD_TYPE = 'households';

    /** The type a group a person is in at the source is listed under, where what it brings cannot be placed or differs. */
    public const string GROUP_TYPE = 'groups';

    /** The type a subscription a payment company runs itself is listed under when it cannot be placed. */
    public const string LEGACY_SUBSCRIPTION_TYPE = 'legacySubscriptions';

    /** The type a plan of the source is listed under, where a plan was made from it or it differs from the one made. */
    public const string PLAN_TYPE = 'plans';

    /** The type a program made from a source's events is listed under, by the title it was made from. */
    public const string PROGRAM_TYPE = 'programs';

    /** How many plans, certifications and programs the run made from the source's plans, groups and sessions. */
    private int $madePlans = 0;

    private int $madeCertifications = 0;

    private int $madePrograms = 0;

    /** Why the source gave none of its groups though it reads them, where its own settings leave them unread; null otherwise. */
    private ?string $groupsUnread = null;

    /** How many chat transports that carry chat are in use, where the setting names none for the source and that is not one; null otherwise. */
    private ?int $chatTransportsUnnamed = null;

    /** @var array<string, int> Each outcome's count, by its value. */
    private array $outcomes = [];

    /** @var list<array{type: string, reference: string, reason: string, personId: ?int, notPlaced: bool, linkable: bool, name: ?string, at: ?\DateTimeImmutable, recordType: ?PluginReferenceType, recordId: ?int, step: ?string, stepAt: ?ImportStepPlace, differences: list<array{field: string, source: ?string, here: ?string}>}> What could not be placed, and the differences. */
    private array $unplaced = [];

    /** How many people made look like someone already on record. */
    public int $possibleDuplicates = 0;

    /** @var array<string, list<string>> The source ids read, by the type's value. */
    private array $read = [];

    /** @var list<array{externalId: string, personId: int, householdRef: ?string, payer: bool, given: bool, since: ?string}> Each person placed, with the household the source puts them in. */
    private array $placed = [];

    /** How many people placed carried a chat account, and how many of them were left tied to it. */
    private int $chatAccountsRead = 0;

    private int $chatAccountsTied = 0;

    /** How many access cards the records of people placed named, and how many of them their person holds here after the run. */
    private int $accessCardsRead = 0;

    private int $accessCardsHeld = 0;

    /** @var array<string, true> The digests of the access cards the records of this run named, never a number, so two records that name one card are told apart. */
    private array $accessCardDigests = [];

    /** How many records of people carried a subscription at a payment company, and how many of those are on record here. */
    private int $legacySubscriptionsRead = 0;

    private int $legacySubscriptionsRecorded = 0;

    /** @var list<array{name: string, mapped: bool, source: int, here: int, notACertification: bool, deleted: bool}> The groups of the source, for the comparison. */
    private array $groups = [];

    /** @var list<array{reference: string, planId: ?int, membershipId: ?int, status: ?MembershipStatus, personReference: ?string, inForce: bool}> Each membership read. */
    private array $memberships = [];

    /** @var array<string, true> The source's ids of the records of memberships read that the source has switched off. */
    private array $switchedOff = [];

    /** @var array<int, true> The memberships this run ended because their holder's record moved to another plan, by row key. */
    private array $ended = [];

    /** @var array<int, true> The people who sign in here that this run first linked by a match, by row key. */
    private array $matchedSigningIn = [];

    /** @var array<string, true> The source's ids of the households the people read named, placed or not. */
    private array $householdsNamed = [];

    /** Whether the run read the source's events, and so compares them. */
    private bool $sessionsRead = false;

    /** Whether the sessions were read as outlines, so some may wait for a read in full; null where none were read. */
    private ?bool $sessionsFromOutlines = null;

    /** How many sessions wait for a read in full that this run did not make. */
    private int $sessionsToBring = 0;

    /** How many linked events of type Event of the source this run read whose titles match more than one program. */
    private int $matchingManyPrograms = 0;

    /** How many linked events of type Event of the source this run read whose titles match no program whole but hold a program's name. */
    private int $holdingProgramNames = 0;

    /** @var array<string, int> How many linked events of type Event of the source this run read carry each tag that marks an event of type Event, by the tag as the setting has it. */
    private array $typeEventsByTag = [];

    /** How many linked events of type Event of the source this run read carry no tag. */
    private int $untaggedTypeEvents = 0;

    /** How many linked events of type Event of the source this run read have a title the setting lists as marking an event of type Event. */
    private int $typeEventsByTitle = 0;

    /** How many the source says are registered for the sessions this run read, summed. */
    private int $registeredAtSource = 0;

    /** How many the source says were checked in at the sessions this run read, summed. */
    private int $checkedInAtSource = 0;

    /**
     * Count one record's outcome. An unplaced record is counted by {@see unplaced()}.
     *
     * @param  ImportOutcome  $outcome  What was done with it.
     */
    public function count(ImportOutcome $outcome): void
    {
        $this->outcomes[$outcome->value] = ($this->outcomes[$outcome->value] ?? 0) + 1;
    }

    /**
     * How many records came to an outcome.
     *
     * @param  ImportOutcome  $outcome  The outcome.
     */
    public function counted(ImportOutcome $outcome): int
    {
        return $this->outcomes[$outcome->value] ?? 0;
    }

    /**
     * List a record that could not be placed, and count it.
     *
     * @param  string  $type  Its type at the source.
     * @param  string  $reference  The source's reference for it.
     * @param  string  $reason  Why, for an admin.
     * @param  bool  $linkable  Whether it is a person's record that was read and matched nobody, so an
     *                          admin may link it to a person by hand.
     * @param  ?int  $personId  The row key of the person here it is about; null for none.
     * @param  ?LineDetails  $details  What the line says beside its reason; null for nothing more.
     */
    public function unplaced(string $type, string $reference, string $reason, bool $linkable = false, ?int $personId = null, ?LineDetails $details = null): void
    {
        $this->unplaced[] = self::entry($type, $reference, $reason, $personId, true, $linkable, $details);
        $this->count(ImportOutcome::Unplaced);
    }

    /**
     * List a record the run was refused writing, with the refusal's words, and count it refused once.
     *
     * @param  string  $type  Its type at the source.
     * @param  string  $reference  The source's reference for it.
     * @param  string  $reason  Why, for an admin.
     * @param  ?int  $personId  The row key of the person here it is about; null for none.
     * @param  ?LineDetails  $details  What the line says beside its reason; null for nothing more.
     */
    public function refused(string $type, string $reference, string $reason, ?int $personId = null, ?LineDetails $details = null): void
    {
        $this->unplaced[] = self::entry($type, $reference, $reason, $personId, false, false, $details);
        $this->count(ImportOutcome::Refused);
    }

    /**
     * What could not be placed, with the differences and the refusals listed, in the order it was met.
     *
     * @return list<array{type: string, reference: string, reason: string, personId: ?int, notPlaced: bool, linkable: bool, name: ?string, at: ?\DateTimeImmutable, recordType: ?PluginReferenceType, recordId: ?int, step: ?string, stepAt: ?ImportStepPlace, differences: list<array{field: string, source: ?string, here: ?string}>}>
     */
    public function unplacedRecords(): array
    {
        return $this->unplaced;
    }

    /**
     * Note a source id read.
     *
     * @param  ImportType  $type  Its type.
     * @param  string  $externalId  The source's id.
     */
    public function read(ImportType $type, string $externalId): void
    {
        $this->read[$type->value][] = $externalId;
    }

    /**
     * Every source id read of a type.
     *
     * @param  ImportType  $type  The type.
     * @return list<string>
     */
    public function readOf(ImportType $type): array
    {
        return $this->read[$type->value] ?? [];
    }

    /**
     * List a difference found in a record that was placed, beside the records not placed; it counts no
     * outcome, since the record's own is counted.
     *
     * @param  string  $type  Its type at the source.
     * @param  string  $reference  The source's reference for it.
     * @param  string  $reason  What differs, for an admin; it names nobody.
     * @param  ?int  $personId  The row key of the person here it is about, whose name an admin reads beside it; null for none.
     * @param  ?LineDetails  $details  What the line says beside its reason; null for nothing more.
     */
    public function difference(string $type, string $reference, string $reason, ?int $personId = null, ?LineDetails $details = null): void
    {
        $this->unplaced[] = self::entry($type, $reference, $reason, $personId, false, false, $details);
    }

    /**
     * List a difference as {@see difference()} does, unless the same line is listed already, so a line about
     * something many records share is listed once a run.
     *
     * @param  string  $type  Its type at the source.
     * @param  string  $reference  The source's reference for it.
     * @param  string  $reason  What differs, for an admin; it names nobody.
     * @param  ?LineDetails  $details  What the line says beside its reason; null for nothing more.
     */
    public function differenceOnce(string $type, string $reference, string $reason, ?LineDetails $details = null): void
    {
        foreach ($this->unplaced as $entry) {
            if (! $entry['notPlaced'] && $entry['type'] === $type && $entry['reference'] === $reference && $entry['reason'] === $reason) {
                return;
            }
        }
        $this->difference($type, $reference, $reason, null, $details);
    }

    /**
     * One line as the tally keeps it, with at most {@see LineDetails::MOST_DIFFERENCES} fields that differ.
     *
     * @return array{type: string, reference: string, reason: string, personId: ?int, notPlaced: bool, linkable: bool, name: ?string, at: ?\DateTimeImmutable, recordType: ?PluginReferenceType, recordId: ?int, step: ?string, stepAt: ?ImportStepPlace, differences: list<array{field: string, source: ?string, here: ?string}>}
     */
    private static function entry(string $type, string $reference, string $reason, ?int $personId, bool $notPlaced, bool $linkable, ?LineDetails $details): array
    {
        return [
            'type' => $type,
            'reference' => $reference,
            'reason' => $reason,
            'personId' => $personId,
            'notPlaced' => $notPlaced,
            'linkable' => $linkable,
            'name' => $details?->name,
            'at' => $details?->at,
            'recordType' => $details?->recordType,
            'recordId' => $details?->recordType === PluginReferenceType::Person ? null : $details?->recordId,
            'step' => $details?->step,
            'stepAt' => $details?->stepAt,
            'differences' => array_slice($details->differences ?? [], 0, LineDetails::MOST_DIFFERENCES),
        ];
    }

    /**
     * Note a person placed, with the household the source puts them in. A person merged here from two of
     * the source's records is noted once: by the record that names a household where only one does.
     *
     * @param  ?string  $householdReference  The source's id for the household; null when it puts them in none.
     * @param  string  $externalId  The source's id for the person.
     * @param  int  $personId  The person's row key here.
     * @param  bool  $payer  Whether the source names them as its payer.
     * @param  bool  $given  Whether the record carried the field at all: one that did not says nothing of a household.
     * @param  ?string  $since  The first day of their place that the source gives, `Y-m-d`; null for none.
     * @return bool False where the person was noted already, from another record of theirs, in another
     *              household: the two disagree, so neither moves them.
     */
    public function household(?string $householdReference, string $externalId, int $personId, bool $payer, bool $given = true, ?string $since = null): bool
    {
        foreach ($this->placed as $index => $entry) {
            if ($entry['personId'] !== $personId) {
                continue;
            }
            // A person merged from two records: the record that names a household is followed, and two that name different ones change nothing.
            if (! $given || $householdReference === null) {
                return true;
            }
            if (! $entry['given'] || $entry['householdRef'] === null) {
                $this->placed[$index] = ['externalId' => $externalId, 'personId' => $personId, 'householdRef' => $householdReference, 'payer' => $payer, 'given' => $given, 'since' => $since];

                return true;
            }
            if ($entry['householdRef'] === $householdReference) {
                return true;
            }
            $this->placed[$index]['given'] = false;

            return false;
        }
        $this->placed[] = ['externalId' => $externalId, 'personId' => $personId, 'householdRef' => $householdReference, 'payer' => $payer, 'given' => $given, 'since' => $since];

        return true;
    }

    /**
     * The source's id for the household the source puts a person placed in, or null for none.
     *
     * @param  int  $personId  The person's row key here.
     */
    public function householdOf(int $personId): ?string
    {
        foreach ($this->placed as $person) {
            if ($person['personId'] === $personId && $person['householdRef'] !== null) {
                return $person['householdRef'];
            }
        }

        return null;
    }

    /**
     * Every person placed, in the order met, with the household the source puts them in.
     *
     * @return list<array{externalId: string, personId: int, householdRef: ?string, payer: bool, given: bool, since: ?string}>
     */
    public function placedPeople(): array
    {
        return $this->placed;
    }

    /**
     * Every household the people read named, with its people, in the order met.
     *
     * @return array<string, list<array{externalId: string, personId: int, payer: bool}>>
     */
    public function households(): array
    {
        $households = [];
        foreach ($this->placed as $person) {
            if ($person['householdRef'] !== null) {
                $households[$person['householdRef']][] = ['externalId' => $person['externalId'], 'personId' => $person['personId'], 'payer' => $person['payer']];
            }
        }

        return $households;
    }

    /**
     * Note the household a record of people read names, whether or not the record is placed.
     *
     * @param  ?string  $householdReference  The source's id for the household; null for none.
     */
    public function householdNamed(?string $householdReference): void
    {
        if ($householdReference !== null) {
            $this->householdsNamed[$householdReference] = true;
        }
    }

    /**
     * The source's ids of every household the people read named, placed or not, in the order met: the
     * households the source still gives.
     *
     * @return list<string>
     */
    public function householdsNamed(): array
    {
        return array_map(strval(...), array_keys($this->householdsNamed));
    }

    /**
     * Note a chat account a person placed carried.
     *
     * @param  bool  $tied  Whether the person is tied to it here after the run.
     */
    public function chatAccount(bool $tied): void
    {
        $this->chatAccountsRead++;
        $this->chatAccountsTied += $tied ? 1 : 0;
    }

    /**
     * How many chat accounts the people placed carried, and how many of them they are tied to here.
     *
     * @return array{read: int, tied: int}
     */
    public function chatAccounts(): array
    {
        return ['read' => $this->chatAccountsRead, 'tied' => $this->chatAccountsTied];
    }

    /**
     * Note an access card a record of a person placed named: it is counted, and never kept.
     *
     * @param  bool  $held  Whether the person holds it here after the run.
     */
    public function accessCard(bool $held): void
    {
        $this->accessCardsRead++;
        $this->accessCardsHeld += $held ? 1 : 0;
    }

    /**
     * Note that a record of this run named an access card, by its digest, and say whether an earlier
     * record of the run named it already.
     *
     * @param  string  $digest  The card's digest, never its number.
     */
    public function accessCardNamed(string $digest): bool
    {
        $before = isset($this->accessCardDigests[$digest]);
        $this->accessCardDigests[$digest] = true;

        return $before;
    }

    /**
     * How many access cards the records of people placed named, and how many of them their person holds here.
     *
     * @return array{read: int, held: int}
     */
    public function accessCards(): array
    {
        return ['read' => $this->accessCardsRead, 'held' => $this->accessCardsHeld];
    }

    /**
     * Note a subscription at a payment company a record of people carried.
     *
     * @param  bool  $recorded  Whether the person's subscription with that id is on record here after the run.
     */
    public function legacySubscription(bool $recorded): void
    {
        $this->legacySubscriptionsRead++;
        $this->legacySubscriptionsRecorded += $recorded ? 1 : 0;
    }

    /**
     * How many subscriptions the records of people carried, and how many of them are on record here.
     *
     * @return array{read: int, recorded: int}
     */
    public function legacySubscriptions(): array
    {
        return ['read' => $this->legacySubscriptionsRead, 'recorded' => $this->legacySubscriptionsRecorded];
    }

    /**
     * Note a plan the run made from a plan of the source.
     */
    public function madePlan(): void
    {
        $this->madePlans++;
    }

    /**
     * Note a certification the run made from a group of the source.
     */
    public function madeCertification(): void
    {
        $this->madeCertifications++;
    }

    /**
     * Note a program the run made from a session of the source.
     */
    public function madeProgram(): void
    {
        $this->madePrograms++;
    }

    /**
     * How many plans, certifications and programs the run made from the source.
     *
     * @return array{plans: int, certifications: int, programs: int}
     */
    public function made(): array
    {
        return ['plans' => $this->madePlans, 'certifications' => $this->madeCertifications, 'programs' => $this->madePrograms];
    }

    /**
     * Note why the source gave none of its groups though it reads them: its own settings leave them unread.
     *
     * @param  string  $why  The source's words, for an admin.
     */
    public function groupsUnread(string $why): void
    {
        $this->groupsUnread = $why;
    }

    /**
     * Why the source gave none of its groups though it reads them; null where it read them.
     */
    public function whyGroupsUnread(): ?string
    {
        return $this->groupsUnread;
    }

    /**
     * Note how many chat transports that carry chat are in use, where the setting names none for the source
     * and so none was taken, since that is not one.
     *
     * @param  int  $count  How many.
     */
    public function chatTransportsUnnamed(int $count): void
    {
        $this->chatTransportsUnnamed = $count;
    }

    /**
     * How many chat transports that carry chat are in use where the setting names none for the source and
     * none was taken; null where one was named or taken.
     */
    public function unnamedChatTransports(): ?int
    {
        return $this->chatTransportsUnnamed;
    }

    /**
     * Note a group of the source, for the comparison: how many people the records read put in it, and,
     * for a group the certification map names, how many of them hold here every certification it stands
     * for.
     *
     * @param  string  $name  Its name, or its id where the source gives no name.
     * @param  bool  $mapped  Whether the certification map names it.
     * @param  int  $source  How many records of people read put a person in it.
     * @param  int  $here  How many of those people hold here every certification it stands for; none where it is not mapped.
     * @param  bool  $notACertification  Whether the map marks it with an empty entry, as status for no certification.
     * @param  bool  $deleted  Whether every certification here its map entry or its link names is deleted, so it stands for none.
     */
    public function group(string $name, bool $mapped, int $source, int $here, bool $notACertification = false, bool $deleted = false): void
    {
        $this->groups[] = ['name' => $name, 'mapped' => $mapped, 'source' => $source, 'here' => $here, 'notACertification' => $notACertification, 'deleted' => $deleted];
    }

    /**
     * Every group noted, in the order met.
     *
     * @return list<array{name: string, mapped: bool, source: int, here: int, notACertification: bool, deleted: bool}>
     */
    public function groups(): array
    {
        return $this->groups;
    }

    /**
     * Note a membership read, for the comparison.
     *
     * @param  string  $reference  The source's id for it.
     * @param  ?int  $planId  The plan here its plan maps to; null when none does.
     * @param  ?int  $membershipId  The membership here it is linked to after the run; null when none.
     * @param  ?MembershipStatus  $status  The status the source gives it.
     * @param  ?string  $personReference  The source's id for the person the record is about; null where it names none.
     * @param  bool  $inForce  Whether the source counts it as held now; for one it has switched off, the
     *                         membership is the one it was linked to, ended or not.
     */
    public function membership(string $reference, ?int $planId, ?int $membershipId, ?MembershipStatus $status, ?string $personReference = null, bool $inForce = true): void
    {
        $this->memberships[] = ['reference' => $reference, 'planId' => $planId, 'membershipId' => $membershipId, 'status' => $status, 'personReference' => $personReference, 'inForce' => $inForce];
    }

    /**
     * Every membership read.
     *
     * @return list<array{reference: string, planId: ?int, membershipId: ?int, status: ?MembershipStatus, personReference: ?string, inForce: bool}>
     */
    public function memberships(): array
    {
        return $this->memberships;
    }

    /**
     * Note a record of a membership read that the source has switched off: it is counted on a line of its
     * own, and never among the memberships in force.
     *
     * @param  string  $reference  The source's id for it.
     */
    public function switchedOff(string $reference): void
    {
        $this->switchedOff[$reference] = true;
    }

    /**
     * The source's ids of the records of memberships read that the source has switched off.
     *
     * @return list<string>
     */
    public function switchedOffReferences(): array
    {
        return array_map(strval(...), array_keys($this->switchedOff));
    }

    /**
     * Note a person who signs in here that this run first linked by a match.
     *
     * @param  int  $personId  Their row key.
     */
    public function matchedWhoSignsIn(int $personId): void
    {
        $this->matchedSigningIn[$personId] = true;
    }

    /**
     * Whether this run first linked a person who signs in here by a match.
     *
     * @param  int  $personId  Their row key.
     */
    public function wasMatchedWhoSignsIn(int $personId): bool
    {
        return isset($this->matchedSigningIn[$personId]);
    }

    /**
     * Note a membership this run ended because its holder's record moved to another plan.
     *
     * @param  int  $membershipId  Its row key.
     */
    public function ended(int $membershipId): void
    {
        $this->ended[$membershipId] = true;
    }

    /**
     * Whether this run ended a membership because its holder's record moved to another plan.
     *
     * @param  int  $membershipId  Its row key.
     */
    public function wasEnded(int $membershipId): bool
    {
        return isset($this->ended[$membershipId]);
    }

    /**
     * Note that the run read the source's events, whole, and how many of them wait for a read in full that
     * it did not make.
     *
     * @param  bool  $fromOutlines  Whether they were read as outlines.
     * @param  int  $toBring  How many wait for a read in full.
     */
    public function sessionsRead(bool $fromOutlines, int $toBring): void
    {
        $this->sessionsRead = true;
        $this->sessionsFromOutlines = $fromOutlines;
        $this->sessionsToBring = $toBring;
    }

    /**
     * Whether the run read the source's events.
     */
    public function readSessions(): bool
    {
        return $this->sessionsRead;
    }

    /**
     * How many sessions wait for a read in full that the run did not make; null where the sessions were not
     * read as outlines, so none waits.
     */
    public function sessionsToBring(): ?int
    {
        return $this->sessionsFromOutlines === true ? $this->sessionsToBring : null;
    }

    /**
     * Add what the source says of one session this run read: how many are registered for it, and how many
     * were checked in at it, for the comparison alone.
     *
     * @param  int  $registered  How many are registered.
     * @param  int  $checkedIn  How many were checked in.
     */
    public function sessionCounts(int $registered, int $checkedIn): void
    {
        $this->registeredAtSource += max(0, $registered);
        $this->checkedInAtSource += max(0, $checkedIn);
    }

    /**
     * What the source says of the sessions this run read, summed: how many are registered for them, and how
     * many were checked in at them.
     *
     * @return array{registered: int, checkedIn: int}
     */
    public function sessionCountsAtSource(): array
    {
        return ['registered' => $this->registeredAtSource, 'checkedIn' => $this->checkedInAtSource];
    }

    /**
     * Count a linked event of type Event of the source this run read whose title matches more than one program
     * that the import did not make, or no program whole but holds a program's name.
     *
     * @param  bool  $holdsName  Whether it holds a program's name; it matches more than one otherwise.
     */
    public function programMatch(bool $holdsName): void
    {
        if ($holdsName) {
            $this->holdingProgramNames++;
        } else {
            $this->matchingManyPrograms++;
        }
    }

    /**
     * How many linked events of type Event of the source this run read whose titles match more than one program
     * that the import did not make, and no program whole but hold a program's name.
     *
     * @return array{many: int, holdsName: int}
     */
    public function programMatches(): array
    {
        return ['many' => $this->matchingManyPrograms, 'holdsName' => $this->holdingProgramNames];
    }

    /**
     * Count a linked event of type Event of the source this run read by the tags it carries that mark a session
     * of type Event, or as one with no tag.
     *
     * @param  list<string>  $tags  The tags it carries that mark an event of type Event, as the setting has them; none for a session with no tag.
     */
    public function typeEvent(array $tags): void
    {
        if ($tags === []) {
            $this->untaggedTypeEvents++;

            return;
        }
        foreach (array_values(array_unique($tags)) as $tag) {
            $this->typeEventsByTag[$tag] = ($this->typeEventsByTag[$tag] ?? 0) + 1;
        }
    }

    /**
     * Count a linked event of type Event of the source this run read whose title the setting lists as marking an
     * event of type Event, counted by its title alone, whatever its tags.
     */
    public function typeEventByTitle(): void
    {
        $this->typeEventsByTitle++;
    }

    /**
     * How many linked events of type Event of the source this run read carry each tag that marks an event of type Event,
     * by the tag in the order first met, how many carry no tag, and how many are events of type Event by their
     * title, which are counted there alone.
     *
     * @return array{byTag: array<string, int>, untagged: int, byTitle: int}
     */
    public function typeEvents(): array
    {
        return ['byTag' => $this->typeEventsByTag, 'untagged' => $this->untaggedTypeEvents, 'byTitle' => $this->typeEventsByTitle];
    }
}
