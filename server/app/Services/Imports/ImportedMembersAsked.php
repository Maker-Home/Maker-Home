<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\Notifications\Notifier;
use App\Contracts\People\GuardianshipRepository;
use App\Contracts\SettingsReader;
use App\Enums\Agreements\AgreementSigner;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Requirements\RequirementType;
use App\Enums\WorkingTable;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\Imports\ImportLink;
use App\Models\People\Person;
use App\Services\Agreements\AgreementDocuments;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Agreements\AskedAgreements;
use App\Services\Agreements\PersonUnder18OfSignAgainDue;
use App\Services\Agreements\PlaceAgreementsReader;
use App\Services\Agreements\SignerOfSignAgainDue;
use App\Services\Areas\AreaRequirements;
use App\Services\Audit\WorkingStore;
use App\Services\IdentityChecks\IdentityChecks;
use App\Services\Memberships\MembershipDays;
use App\Services\SignInPages\FrontendHome;
use App\Support\Access\AccessSettings;
use App\Support\Agreements\AgreementReaders;
use App\Support\Areas\AreaChain;
use App\Support\FrontendLinks;
use App\Support\FrontendPaths;
use App\Support\Imports\ImportSettings;
use App\Support\Memberships\MembershipDetails;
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
 * whose membership stands in good standing or in grace. They are asked for what a door at the top asks
 * (AGR-4, ACC-30), read once a run ({@see PlaceAgreementsReader::agreementsAt()}, {@see AreaRequirements}): for
 * each agreement required for entering the building and using tools or listed by the areas at the top that must
 * be signed and is not retired while they are not current in it, all in one notice that names each with its link, and for
 * their ID check, where the list has it, while none is on record ({@see IdentityChecks::latestOf()}). One who
 * signs, whose ID is checked, or whose membership ends is asked nothing more from that run on. Where no
 * agreement is required for entering the building and using tools and the areas at the top list none, nobody
 * is asked for one; where they list no ID check, nobody is asked for it.
 *
 * The first notice of each goes at the first run once the person is asked; each next one once the
 * setting `importedMembersReminderDays` has passed since the last, in the organization's days; and no
 * more than the setting `importedMembersReminderCount` of each in all. The agreements' notice is one count
 * whatever it names, so a person whose count is spent is told nothing of an agreement listed later. A
 * person under 18 is asked with words of their own for each agreement while their own part is still to
 * sign, and each guardian on record of theirs for each while the guardian's part is, by the one reading of
 * who still signs ({@see AgreementSignatures::partsOfEach()}).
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
    private const string CHILD_PATH = FrontendPaths::PORTAL_CHILD;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction each notice sent is written in. Its default connection is asked at each call.
     * @param  ImportedMemberNoticesTable  $table  Whether the notices sent are kept yet.
     * @param  ImportLinkColumns  $links  Which links still lead to their people.
     * @param  MembershipStatuses  $statuses  Where each person stands now.
     * @param  AreaRequirements  $areas  Whether the areas at the top list the ID check.
     * @param  PlaceAgreementsReader  $places  The agreements a door at the top asks.
     * @param  AgreementDocuments  $repository  The current version of each agreement listed.
     * @param  AgreementSignatures  $signatures  Who still signs each agreement listed for each person.
     * @param  IdentityChecks  $identityChecks  Whose ID check is on record.
     * @param  GuardianshipRepository  $guardianships  The guardians on record.
     * @param  Notifier  $notifier  Sends each notice.
     * @param  WorkingStore  $store  The notices sent.
     * @param  SettingsReader  $settings  Whether asking is on, the spacing and the count, the organization's name and the doors' day.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     * @param  MembershipDays  $days  The time now and the organization's today.
     * @param  LoggerInterface  $log  The log.
     * @param  AskedAgreements  $asked  Whom each agreement listed is asked of, read once for a run.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ImportedMemberNoticesTable $table,
        private ImportLinkColumns $links,
        private MembershipStatuses $statuses,
        private AreaRequirements $areas,
        private PlaceAgreementsReader $places,
        private AgreementDocuments $repository,
        private AgreementSignatures $signatures,
        private IdentityChecks $identityChecks,
        private GuardianshipRepository $guardianships,
        private Notifier $notifier,
        private WorkingStore $store,
        private SettingsReader $settings,
        private FrontendHome $frontendHome,
        private MembershipDays $days,
        private LoggerInterface $log,
        private AskedAgreements $asked,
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
        $atTheTop = new AreaChain([]);
        $agreements = $this->places->agreementsAt($atTheTop);
        $identityAsked = false;
        foreach ($this->areas->ofChains([$atTheTop])[0] as $listed) {
            $identityAsked = $identityAsked || $listed->requirement->type === RequirementType::IdentityCheck;
        }
        if ($agreements === [] && ! $identityAsked) {
            return 0;
        }
        $versions = $this->repository->currentVersions($agreements);
        $readers = $this->asked->readersOf($agreements);
        $sent = 0;
        $people = Person::query()->whereNull('merged_into_person_id')
            ->whereIn('id', $this->links->live(ImportLink::query())->where('type', ImportLinkType::Person->value)->select('person_id'));
        $people->chunkById(self::CHUNK, function (Collection $chunk) use ($now, $agreements, $versions, $identityAsked, $readers, &$sent): void {
            /** @var list<Person> $all */
            $all = array_values($chunk->all());
            $sent += $this->askEach($all, $now, $agreements, $versions, $identityAsked, $readers);
        });

        return $sent;
    }

    /**
     * Send the notices due now to some people brought by the import.
     *
     * @param  list<Person>  $people  The people.
     * @param  \DateTimeImmutable  $now  The time now.
     * @param  list<Document>  $agreements  The agreements the areas at the top list; empty for none.
     * @param  array<int, DocumentVersion>  $versions  The current version of each, by its row key.
     * @param  bool  $identityAsked  Whether the areas at the top list the ID check.
     * @param  AgreementReaders  $readers  Whom each agreement is asked of, read once for the run.
     * @return int How many were sent.
     */
    private function askEach(array $people, \DateTimeImmutable $now, array $agreements, array $versions, bool $identityAsked, AgreementReaders $readers): int
    {
        $statuses = $this->statuses->getStatusesNow($people);
        $members = array_values(array_filter($people, static fn (Person $person): bool => in_array($statuses[$person->id] ?? null, [MembershipStatus::Good, MembershipStatus::Grace], true)));
        if ($members === []) {
            return 0;
        }
        $keys = array_map(static fn (Person $person): int => $person->id, $members);
        $checked = $identityAsked ? $this->identityChecks->latestOf($keys) : [];
        $missing = $this->missingOfEach($members, $agreements, $now, $readers);
        $before = $this->sentBefore($keys);
        $sent = 0;
        foreach ($members as $member) {
            $theirs = $missing[$member->id] ?? [];
            if ($theirs !== [] && $this->due($before[$member->id][ImportedMembersNotices::AGREEMENTS_ASKED] ?? null, $now)) {
                $sent += $this->sendOnce($member, ImportedMembersNotices::AGREEMENTS_ASKED, $before, $now, fn (string $origin): bool => $this->askForAgreements($member, $theirs, $versions, $origin));
            }
            if ($identityAsked && ! isset($checked[$member->id]) && $this->due($before[$member->id][ImportedMembersNotices::IDENTITY_CHECK_ASKED] ?? null, $now)) {
                $sent += $this->sendOnce($member, ImportedMembersNotices::IDENTITY_CHECK_ASKED, $before, $now, function (string $origin) use ($member): bool {
                    $this->notifier->send(ImportedMembersNotices::IDENTITY_CHECK_ASKED, new NotificationTarget(Recipient::person($member), $this->values($member)), $origin);

                    return true;
                });
            }
        }

        return $sent;
    }

    /**
     * The agreements asked of each of some people (AGR-4) that each is not current in, with the parts each takes
     * and who still signs it, read for them all at once.
     *
     * @param  list<Person>  $members  The people.
     * @param  list<Document>  $agreements  The agreements listed.
     * @param  \DateTimeImmutable  $now  The time now.
     * @param  AgreementReaders  $readers  Whom each agreement is asked of, read once for the run.
     * @return array<int, list<array{agreement: Document, signers: list<AgreementSigner>, stillToSign: non-empty-list<AgreementSigner>}>> By the person's row key, in the agreements' order; a person current in each is left out.
     */
    private function missingOfEach(array $members, array $agreements, \DateTimeImmutable $now, AgreementReaders $readers): array
    {
        if ($agreements === []) {
            return [];
        }
        $asked = [];
        foreach ($members as $member) {
            foreach ($agreements as $agreement) {
                if (! $readers->asked($member, $agreement)) {
                    continue;
                }
                $asked[] = [$member, $agreement];
            }
        }
        $missing = [];
        foreach ($this->signatures->partsOfEach($asked, $now) as $index => $parts) {
            [$member, $agreement] = $asked[$index];
            if ($parts['stillToSign'] !== []) {
                $missing[$member->id][] = ['agreement' => $agreement, 'signers' => $parts['signers'], 'stillToSign' => $parts['stillToSign']];
            }
        }

        return $missing;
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

        return $before['sent'] < $count && $this->days->dayOf($now) >= MembershipDetails::addDays($this->days->dayOf($before['last']), $apart);
    }

    /**
     * Hand a person's next notice of one thing to the notifier, under an origin of its own number, and
     * keep that it was sent where anything was. One a transport could not take now is kept as not sent, so
     * the next run hands it over again under the same origin; one with nobody to go to is not counted.
     *
     * @param  Person  $member  The person asked.
     * @param  string  $key  The notice that asks it, by which its notices are counted.
     * @param  array<int, array<string, array{sent: int, last: \DateTimeImmutable}>>  $before  What was sent before.
     * @param  \DateTimeImmutable  $now  The time now.
     * @param  \Closure(string): bool  $send  Sends it under an origin; false where it had nobody to go to.
     * @return int 1 where it was sent now, 0 otherwise.
     */
    private function sendOnce(Person $member, string $key, array $before, \DateTimeImmutable $now, \Closure $send): int
    {
        $number = ($before[$member->id][$key]['sent'] ?? 0) + 1;
        try {
            if (! $send($key.'.'.$member->public_id.'.'.$number)) {
                return 0;
            }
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
     * Ask for the agreements not on file, in one notice that names each with the link to sign its current
     * version: an adult by the one notice; a person under 18 with words of their own, naming those whose own
     * part is still to sign, and each guardian on record of theirs, naming those whose guardian's part is.
     *
     * @param  Person  $member  The person asked.
     * @param  non-empty-list<array{agreement: Document, signers: list<AgreementSigner>, stillToSign: non-empty-list<AgreementSigner>}>  $missing  The agreements they are not current in.
     * @param  array<int, DocumentVersion>  $versions  The current version of each agreement listed, by its row key.
     * @param  string  $origin  What makes a repeat a repeat.
     * @return bool Whether any message was handed over: none where only a guardian's part is left and no
     *              guardian is on record.
     *
     * @throws MessageNotYetSent When a transport could not take a message now.
     */
    private function askForAgreements(Person $member, array $missing, array $versions, string $origin): bool
    {
        $doors = $this->doorsAskFrom();
        $own = fn (Document $agreement): string => $this->link(SignerOfSignAgainDue::SIGN_PATH.$agreement->public_id.'/versions/'.$versions[$agreement->id]->number);
        if (! in_array(AgreementSigner::Guardian, $missing[0]['signers'], true)) {
            $this->notifier->send(ImportedMembersNotices::AGREEMENTS_ASKED, new NotificationTarget(Recipient::person($member), [
                ...$this->values($member),
                ImportedMembersNotices::DOORS_ASK_FROM => $doors,
                ImportedMembersNotices::TO_SIGN => $this->toSign($missing, $versions, $own),
            ]), $origin);

            return true;
        }
        $guardians = $this->guardianships->getGuardians($member);
        $byThem = array_values(array_filter($missing, static fn (array $each): bool => in_array(AgreementSigner::Person, $each['stillToSign'], true)));
        if ($byThem !== []) {
            $this->notifier->send(ImportedMembersNotices::AGREEMENTS_ASKED_MINOR, new NotificationTarget(Recipient::person($member), [
                ...$this->values($member),
                ImportedMembersNotices::NO_GUARDIAN => $guardians === [] ? PersonUnder18OfSignAgainDue::NO_GUARDIAN_WORDS : '',
                ImportedMembersNotices::DOORS_ASK_FROM => $doors,
                ImportedMembersNotices::TO_SIGN => $this->toSign($byThem, $versions, $own),
            ]), $origin);
        }
        $byGuardian = array_values(array_filter($missing, static fn (array $each): bool => in_array(AgreementSigner::Guardian, $each['stillToSign'], true)));
        if ($byGuardian === [] || $guardians === []) {
            return $byThem !== [];
        }
        $forChild = fn (Document $agreement): string => $this->link(self::CHILD_PATH.$member->public_id.'/agreements/'.$agreement->public_id.'/versions/'.$versions[$agreement->id]->number);
        $lines = $this->toSign($byGuardian, $versions, $forChild);
        foreach ($guardians as $guardian) {
            $this->notifier->send(ImportedMembersNotices::AGREEMENTS_ASKED_GUARDIAN, new NotificationTarget(Recipient::person($guardian), [
                ...$this->values($guardian),
                ImportedMembersNotices::CHILD => $member->display_name,
                ImportedMembersNotices::DOORS_ASK_FROM => $doors,
                ImportedMembersNotices::TO_SIGN => $lines,
            ]), $origin);
        }

        return true;
    }

    /**
     * The list of agreements a notice names, one a line: the title of its current version, then its link.
     *
     * @param  list<array{agreement: Document, signers: list<AgreementSigner>, stillToSign: non-empty-list<AgreementSigner>}>  $missing  The agreements.
     * @param  array<int, DocumentVersion>  $versions  The current version of each, by its row key.
     * @param  \Closure(Document): string  $link  The link that signs one.
     */
    private function toSign(array $missing, array $versions, \Closure $link): string
    {
        return implode("\n", array_map(static fn (array $each): string => $versions[$each['agreement']->id]->title.': '.$link($each['agreement']), $missing));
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
     * From which day the doors ask the agreements of a member brought by the import, in words, where the
     * setting `importedMembersAgreementsAskedFrom` names a day still to come; empty otherwise, since from
     * then they ask them already.
     */
    private function doorsAskFrom(): string
    {
        $from = $this->settings->text(AccessSettings::IMPORTED_MEMBERS_AGREEMENTS_ASKED_FROM);
        $day = $from === '' ? false : \DateTimeImmutable::createFromFormat('!Y-m-d', $from);
        if ($day === false || $from <= $this->days->today()) {
            return '';
        }

        return ' From '.$day->format(self::DAY_WORDS).', the doors ask for them.';
    }

    /**
     * A link to a page of the frontend.
     *
     * @param  string  $path  The page's path, from its first slash.
     */
    private function link(string $path): string
    {
        return FrontendLinks::of($this->frontendHome)->to($path);
    }
}
