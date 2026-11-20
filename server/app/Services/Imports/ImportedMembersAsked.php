<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\Notifications\Notifier;
use App\Contracts\People\Guardianships;
use App\Contracts\SettingsReader;
use App\Enums\Agreements\AgreementSigner;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Memberships\Standing;
use App\Enums\WorkingTable;
use App\Models\Documents\Document;
use App\Models\Imports\ImportLink;
use App\Models\People\Person;
use App\Services\Agreements\AgreementDocuments;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Agreements\PersonUnder18OfSignAgainDue;
use App\Services\Agreements\SignerOfSignAgainDue;
use App\Services\Audit\WorkingStore;
use App\Services\IdentityChecks\IdentityChecks;
use App\Services\Memberships\MembershipDays;
use App\Services\Registrations\RegistrationChecks;
use App\Support\Access\AccessSettings;
use App\Support\Imports\ImportSettings;
use App\Support\Memberships\MembershipFacts;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Collection;
use Psr\Log\LoggerInterface;

/**
 * Asks each member brought by the import for what they lack, with reminders (docs/design.md MIG-24,
 * MEM-18, AGR-8, NTF-1, NTF-4, P6). Who is asked is worked out at each run, as things stand then: a
 * person whose record came from the import, by a live link ({@see ImportedAccessPeople}), not merged,
 * whose membership stands in good standing or in grace. They are asked for the waiver, the agreement the
 * setting `eventWaiverAgreement` names, while they are not current in it, and for their ID check while
 * none is on record ({@see IdentityChecks::latestOf()}). One who signs, whose ID is checked, or whose
 * membership ends is asked nothing more from that run on. Where no waiver is named, nobody is asked for
 * one, since there is nothing to sign.
 *
 * The first notice of each goes at the first run once the person is asked; each next one once the
 * setting `importedMembersReminderDays` has passed since the last, in the organization's days; and no
 * more than the setting `importedMembersReminderCount` of each in all. A person under 18 is asked with
 * words of their own while their own part is still to sign, and each guardian on record of theirs while
 * the guardian's part is, by the one reading of who still signs ({@see AgreementSignatures::partsOfEach()}).
 *
 * Each notice sent is working state, kept in `imported_member_notices` by person, notice and number, and
 * written once it was handed to the notifier, which sends nothing twice for one origin: so a run tried
 * again, two runs at once and a run by hand send each once, and one a transport could not take now is
 * handed over again by the next run. Nothing here refuses anyone anything. While the setting
 * `importedMembersAskingEnabled` is off, as it starts, a run reads nobody, sends nothing and writes
 * nothing; turned on again, each person's notices go on from the number they reached. Until the table is
 * there, a run asks nobody.
 */
final readonly class ImportedMembersAsked
{
    /** How many people a run reads at once. */
    private const int CHUNK = 200;

    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /** How a day is written in a notice. */
    private const string DAY_WORDS = 'l, F j, Y';

    /** The path of a child's page of the portal, before the child's id. */
    private const string CHILD_PATH = '/portal/profile/children/';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction each notice sent is written in. Its default connection is asked at each call.
     * @param  ImportedMemberNoticesTable  $table  Whether the notices sent are kept yet.
     * @param  ImportLinkColumns  $links  Which links still lead to their people.
     * @param  MembershipStandings  $standings  Where each person stands now.
     * @param  RegistrationChecks  $checks  Which agreement is the waiver.
     * @param  AgreementDocuments  $book  The waiver's current version.
     * @param  AgreementSignatures  $signatures  Who still signs the waiver for each person.
     * @param  IdentityChecks  $identityChecks  Whose ID check is on record.
     * @param  Guardianships  $guardianships  The guardians on record.
     * @param  Notifier  $notifier  Sends each notice.
     * @param  WorkingStore  $store  The notices sent.
     * @param  SettingsReader  $settings  Whether asking is on, the spacing and the count, the organization's name, the frontend's address and the doors' day.
     * @param  MembershipDays  $days  The time now and the organization's today.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ImportedMemberNoticesTable $table,
        private ImportLinkColumns $links,
        private MembershipStandings $standings,
        private RegistrationChecks $checks,
        private AgreementDocuments $book,
        private AgreementSignatures $signatures,
        private IdentityChecks $identityChecks,
        private Guardianships $guardianships,
        private Notifier $notifier,
        private WorkingStore $store,
        private SettingsReader $settings,
        private MembershipDays $days,
        private LoggerInterface $log,
    ) {}

    /**
     * Send each notice due now to each member brought by the import, each once.
     *
     * @return int How many notices were sent in this run, one for each person asked for each thing.
     */
    public function ask(): int
    {
        if (! $this->settings->boolean(ImportSettings::ASKING_ENABLED) || ! $this->table->isThere()) {
            return 0;
        }
        $now = $this->days->now();
        $waiver = $this->checks->waiverAgreement();
        $sent = 0;
        $people = Person::query()->whereNull('merged_into_person_id')
            ->whereIn('id', $this->links->live(ImportLink::query())->where('type', ImportLinkType::Person->value)->select('person_id'));
        $people->chunkById(self::CHUNK, function (Collection $chunk) use ($now, $waiver, &$sent): void {
            /** @var list<Person> $all */
            $all = array_values($chunk->all());
            $sent += $this->askEach($all, $now, $waiver);
        });

        return $sent;
    }

    /**
     * Send the notices due now to some people brought by the import.
     *
     * @param  list<Person>  $people  The people.
     * @param  \DateTimeImmutable  $now  The time now.
     * @param  ?Document  $waiver  The waiver; null where none is named.
     * @return int How many were sent.
     */
    private function askEach(array $people, \DateTimeImmutable $now, ?Document $waiver): int
    {
        $standings = $this->standings->peopleNow($people);
        $members = array_values(array_filter($people, static fn (Person $person): bool => in_array($standings[$person->id] ?? null, [Standing::Good, Standing::Grace], true)));
        if ($members === []) {
            return 0;
        }
        $keys = array_map(static fn (Person $person): int => $person->id, $members);
        $checked = $this->identityChecks->latestOf($keys);
        $parts = [];
        if ($waiver !== null) {
            $asked = [];
            foreach ($members as $member) {
                $asked[$member->id] = [$member, $waiver];
            }
            $parts = $this->signatures->partsOfEach($asked, $now);
        }
        $before = $this->sentBefore($keys);
        $sent = 0;
        foreach ($members as $member) {
            $stillToSign = $parts[$member->id]['stillToSign'] ?? [];
            if ($waiver !== null && $stillToSign !== [] && $this->due($before[$member->id][ImportedMembersNotices::WAIVER_ASKED] ?? null, $now)) {
                $under18 = in_array(AgreementSigner::Guardian, $parts[$member->id]['signers'], true);
                $sent += $this->sendOnce($member, ImportedMembersNotices::WAIVER_ASKED, $before, $now, function (string $origin) use ($member, $waiver, $under18, $stillToSign): void {
                    $this->askForWaiver($member, $waiver, $under18, $stillToSign, $origin);
                });
            }
            if (! isset($checked[$member->id]) && $this->due($before[$member->id][ImportedMembersNotices::IDENTITY_CHECK_ASKED] ?? null, $now)) {
                $sent += $this->sendOnce($member, ImportedMembersNotices::IDENTITY_CHECK_ASKED, $before, $now, function (string $origin) use ($member): void {
                    $this->notifier->send(ImportedMembersNotices::IDENTITY_CHECK_ASKED, new NotificationTarget(Recipient::person($member), $this->values($member)), $origin);
                });
            }
        }

        return $sent;
    }

    /**
     * Whether the next notice of one thing is due for a person now: the first at once, each next one once
     * the setting's days have passed since the last in the organization's days, and none past the
     * setting's count.
     *
     * @param  ?array{sent: int, last: \DateTimeImmutable}  $before  What was sent of it before; null for nothing.
     * @param  \DateTimeImmutable  $now  The time now.
     */
    private function due(?array $before, \DateTimeImmutable $now): bool
    {
        if ($before === null) {
            return true;
        }
        $count = min(max($this->settings->integer(ImportSettings::REMINDER_COUNT), ImportSettings::LEAST_REMINDER_COUNT), ImportSettings::MOST_REMINDER_COUNT);
        $apart = min(max($this->settings->integer(ImportSettings::REMINDER_DAYS), ImportSettings::LEAST_REMINDER_DAYS), ImportSettings::MOST_REMINDER_DAYS);

        return $before['sent'] < $count && $this->days->dayOf($now) >= MembershipFacts::addDays($this->days->dayOf($before['last']), $apart);
    }

    /**
     * Hand a person's next notice of one thing to the notifier, under an origin of its own number, and
     * keep that it was sent. One a transport could not take now is kept as not sent, so the next run
     * hands it over again under the same origin.
     *
     * @param  Person  $member  The person asked.
     * @param  string  $key  The notice that asks it, by which its notices are counted.
     * @param  array<int, array<string, array{sent: int, last: \DateTimeImmutable}>>  $before  What was sent before.
     * @param  \DateTimeImmutable  $now  The time now.
     * @param  \Closure(string): void  $send  Sends it under an origin.
     * @return int 1 where it was sent now, 0 otherwise.
     */
    private function sendOnce(Person $member, string $key, array $before, \DateTimeImmutable $now, \Closure $send): int
    {
        $number = ($before[$member->id][$key]['sent'] ?? 0) + 1;
        try {
            $send($key.'.'.$member->public_id.'.'.$number);
        } catch (MessageNotYetSent) {
            $this->log->warning('A notice asking a member brought by the import waits for a transport that could not take it now', ['personId' => $member->public_id, 'notificationKey' => $key]);

            return 0;
        }
        $written = $this->connections->connection()->transaction(fn (): int => $this->store->statement(
            WorkingTable::ImportedMemberNotices,
            'INSERT INTO imported_member_notices (person_id, notification_key, number, sent_at) VALUES (?, ?, ?, ?::timestamptz) ON CONFLICT DO NOTHING',
            [$member->id, $key, $number, CarbonImmutable::instance($now)->utc()->format(self::MOMENT_FORMAT)],
        ));

        return $written === 1 ? 1 : 0;
    }

    /**
     * Ask for the waiver: an adult by the one notice; a person under 18 with words of their own while their
     * own part is still to sign, and each guardian on record of theirs while the guardian's part is.
     *
     * @param  Person  $member  The person asked.
     * @param  Document  $waiver  The waiver.
     * @param  bool  $under18  Whether its parts are a person under 18's.
     * @param  list<AgreementSigner>  $stillToSign  Who still signs it.
     * @param  string  $origin  What makes a repeat a repeat.
     *
     * @throws MessageNotYetSent When a transport could not take a message now.
     */
    private function askForWaiver(Person $member, Document $waiver, bool $under18, array $stillToSign, string $origin): void
    {
        $version = $this->book->currentVersions([$waiver])[$waiver->id];
        $doors = $this->doorsAskFrom();
        $own = $this->link(SignerOfSignAgainDue::SIGN_PATH.$waiver->public_id.'/versions/'.$version->number);
        if (! $under18) {
            $this->notifier->send(ImportedMembersNotices::WAIVER_ASKED, new NotificationTarget(Recipient::person($member), [...$this->values($member), ImportedMembersNotices::DOORS_ASK_FROM => $doors, ImportedMembersNotices::SIGN_LINK => $own]), $origin);

            return;
        }
        $guardians = $this->guardianships->guardiansOf($member);
        if (in_array(AgreementSigner::Person, $stillToSign, true)) {
            $this->notifier->send(ImportedMembersNotices::WAIVER_ASKED_MINOR, new NotificationTarget(Recipient::person($member), [
                ...$this->values($member),
                ImportedMembersNotices::NO_GUARDIAN => $guardians === [] ? PersonUnder18OfSignAgainDue::NO_GUARDIAN_WORDS : '',
                ImportedMembersNotices::DOORS_ASK_FROM => $doors,
                ImportedMembersNotices::SIGN_LINK => $own,
            ]), $origin);
        }
        if (in_array(AgreementSigner::Guardian, $stillToSign, true)) {
            $forChild = $this->link(self::CHILD_PATH.$member->public_id.'/agreements/'.$waiver->public_id.'/versions/'.$version->number);
            foreach ($guardians as $guardian) {
                $this->notifier->send(ImportedMembersNotices::WAIVER_ASKED_GUARDIAN, new NotificationTarget(Recipient::person($guardian), [
                    ...$this->values($guardian),
                    ImportedMembersNotices::CHILD => $member->display_name,
                    ImportedMembersNotices::DOORS_ASK_FROM => $doors,
                    ImportedMembersNotices::SIGN_LINK => $forChild,
                ]), $origin);
            }
        }
    }

    /**
     * What was sent before to some people, of each thing: how many, and when the last.
     *
     * @param  list<int>  $keys  The people's row keys.
     * @return array<int, array<string, array{sent: int, last: \DateTimeImmutable}>> By person's row key, then by notice.
     */
    private function sentBefore(array $keys): array
    {
        $before = [];
        $rows = $this->store->table(WorkingTable::ImportedMemberNotices)->whereIn('person_id', $keys)
            ->groupBy('person_id', 'notification_key')
            ->selectRaw('person_id, notification_key, count(*) as sent, max(sent_at) as last')
            ->get();
        foreach ($rows as $row) {
            /** @var object{person_id: int|string, notification_key: string, sent: int|string, last: string} $row */
            $before[(int) $row->person_id][$row->notification_key] = ['sent' => (int) $row->sent, 'last' => CarbonImmutable::parse($row->last)->toDateTimeImmutable()];
        }

        return $before;
    }

    /**
     * The values every notice of the asking is filled with: the person's name and the organization's.
     *
     * @param  Person  $person  The person told.
     * @return array{name: string, organization: string}
     */
    private function values(Person $person): array
    {
        return ['name' => $person->display_name, 'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME)];
    }

    /**
     * From which day the doors ask the waiver of a member brought by the import, in words, where the
     * setting `importedMembersWaiverAskedFrom` names a day still to come; empty otherwise, since from then
     * they ask it already.
     */
    private function doorsAskFrom(): string
    {
        $from = $this->settings->text(AccessSettings::IMPORTED_MEMBERS_WAIVER_ASKED_FROM);
        $day = $from === '' ? false : \DateTimeImmutable::createFromFormat('!Y-m-d', $from);
        if ($day === false || $from <= $this->days->today()) {
            return '';
        }

        return ' From '.$day->format(self::DAY_WORDS).', the doors ask for it.';
    }

    /**
     * A link to a page of the frontend.
     *
     * @param  string  $path  The page's path, from its first slash.
     */
    private function link(string $path): string
    {
        return rtrim($this->settings->text(SystemSettings::FRONTEND_ADDRESS), '/').$path;
    }
}
