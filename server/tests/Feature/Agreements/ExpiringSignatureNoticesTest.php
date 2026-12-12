<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Contracts\Notifications\Notifier;
use App\Enums\Agreements\AgreementSigner;
use App\Enums\Catalogue\HookName;
use App\Enums\Notifications\WordingVersion;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Jobs\Agreements\AnnounceExpiringSignatures;
use App\Listeners\Notifications\SendHookNotifications;
use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\Agreements\AgreementNotices;
use App\Services\Agreements\ExpiringSignatureMoments;
use App\Services\Documents\DocumentRepository;
use App\Services\Hooks\HookOutbox;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Agreements\AgreementsSettings;
use App\Support\Documents\DocumentChange;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationTarget;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Permissions\RoleDefinition;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\SettingDeclaration;
use App\Support\Settings\SettingChecks;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\SignInPages\RecordingNotifier;

/**
 * Telling a person ahead that their signature of an agreement expires (docs/design.md AGR-10, AGR-8,
 * NTF-4, P6), with the clock stopped, in a time zone behind UTC: while the setting is off, as it starts, a
 * run reads nobody and sends nothing; on, each person whose signature expires within the days ahead is
 * announced `agreement.signatureExpiring` once, and told with a link to sign it again; one outside the days
 * is told once inside them; an agreement whose signatures never expire tells nobody; a person under 18 and
 * each guardian on record are told by their own notices, only for the part that expires; a day to sign
 * again by that comes first is left to its own notice; the notice checks again at sending, so one who
 * signed again since, or a setting turned off since, sends nothing; the days ahead take 1 to 90; and the
 * reading of who is due does not grow with the people.
 */
final class ExpiringSignatureNoticesTest extends AgreementsTestCase
{
    /** The frontend's address the link is built on. */
    private const string FRONTEND = 'https://members.example.org';

    /** How long a signature of the agreements here counts, in days. */
    private const int LIFETIME = 30;

    private RecordingNotifier $notifier;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->organizationBehindUtc();
        $this->settings->set(SystemSettings::FRONTEND_URL, self::FRONTEND);
        $this->notifier = new RecordingNotifier;
        $this->swap(Notifier::class, $this->notifier);
    }

    public function test_while_the_setting_is_off_as_it_starts_a_run_announces_nothing_and_sends_nothing(): void
    {
        $start = CarbonImmutable::now();
        $agreement = $this->agreement(lifetimeDays: self::LIFETIME);
        $person = $this->people->person();
        $this->sign($agreement, $person);
        $declared = array_values(array_filter(AgreementsSettings::declarations(), static fn (SettingDeclaration $declaration): bool => $declaration->name === AgreementsSettings::EXPIRING_NOTICES_ENABLED));
        $this->assertSame([false], array_map(static fn (SettingDeclaration $declaration): mixed => $declaration->default, $declared));
        $before = count($this->notifier->sent);

        $this->travelTo($start->addDays(20));
        $this->assertSame(0, $this->app->make(ExpiringSignatureMoments::class)->announce());
        $this->app->call([new AnnounceExpiringSignatures, 'handle']);

        $this->assertSame([], $this->hooksOf($person, $agreement));
        $this->assertSame(0, DB::table('agreement_announcements')->where('person_id', $person->id)->count());
        $this->assertCount($before, $this->notifier->sent);
    }

    public function test_an_adult_whose_signature_runs_out_inside_the_days_ahead_is_told_once_with_the_link(): void
    {
        $this->turnOn();
        $start = CarbonImmutable::now();
        $agreement = $this->agreement(lifetimeDays: self::LIFETIME);
        $person = $this->people->person();
        $this->sign($agreement, $person);
        $expiry = $this->dayOf($start->addDays(self::LIFETIME));

        $this->runAt($start->addDays(20));
        $hooks = $this->hooksOf($person, $agreement);
        $this->assertCount(1, $hooks);
        $this->assertSame(['personId' => $person->public_id, 'documentId' => $agreement->public_id], $hooks[0]['ids']);
        $this->assertSame(['expiresOn' => $expiry, 'versionNumber' => 1], $hooks[0]['details']);

        $told = $this->handOut($hooks[0]['id']);
        $this->assertCount(1, $told);
        $this->assertSame($person->id, $told[0]->recipient->person?->id);
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $expiry)?->format('l, F j, Y');
        $link = self::FRONTEND.'/portal/agreements/'.$agreement->public_id.'/versions/1';
        $title = $this->currentOf($agreement)->title;
        $entry = $this->app->make(NotificationCatalogue::class)->find(AgreementNotices::SIGNATURE_EXPIRING);
        $this->assertNotNull($entry);
        $this->assertFalse($entry->canBeTurnedOff);
        $this->assertSame("Your signature of {$title} expires on {$date}", $this->filledSubject(AgreementNotices::SIGNATURE_EXPIRING, $told[0]));
        $this->assertSame("Hello {$person->display_name}. Your signature of {$title} at {$told[0]->values()['organization']} expires on {$date}. Sign it again here: {$link}", $this->filled(AgreementNotices::SIGNATURE_EXPIRING, $told[0]));

        $this->runAt($start->addDays(21));
        $this->runAt($start->addDays(29));
        $this->assertCount(1, $this->hooksOf($person, $agreement), 'A second run tells nothing more.');
    }

    public function test_a_signer_outside_the_set_the_agreement_was_narrowed_to_is_told_nothing(): void
    {
        $this->turnOn();
        $start = CarbonImmutable::now();
        $agreement = $this->agreement(holdsMemberships: false, lifetimeDays: self::LIFETIME);
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Stewards '.bin2hex(random_bytes(4)), []));
        $holder = $this->people->person();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->grantRole($holder, $role, null, ActedBy::system()));
        $outside = $this->people->person();
        $this->sign($agreement, $holder);
        $this->sign($agreement, $outside);
        $this->assertInstanceOf(Document::class, $this->app->make(DocumentRepository::class)->change($agreement, new DocumentChange(true, new PeopleSetChoice(PeopleSetKey::RoleHolders, $role->public_id)), null));

        $this->runAt($start->addDays(20));

        $this->assertCount(1, $this->hooksOf($holder, $agreement), 'A holder of the role is told.');
        $this->assertSame([], $this->hooksOf($outside, $agreement), 'A signer the agreement is no longer asked of is told nothing.');
    }

    public function test_one_whose_signature_runs_out_after_the_days_ahead_is_told_only_once_inside_them(): void
    {
        $this->turnOn();
        $start = CarbonImmutable::now();
        $agreement = $this->agreement(lifetimeDays: self::LIFETIME);
        $person = $this->people->person();
        $this->sign($agreement, $person);

        $this->runAt($start->addDays(10));
        $this->assertSame([], $this->hooksOf($person, $agreement), 'Twenty days ahead is outside the 14.');
        $this->runAt($start->addDays(16));
        $this->assertCount(1, $this->hooksOf($person, $agreement));
    }

    public function test_an_agreement_whose_signatures_never_run_out_tells_nobody(): void
    {
        $this->turnOn();
        $start = CarbonImmutable::now();
        $agreement = $this->agreement();
        $person = $this->people->person();
        $this->sign($agreement, $person);

        $this->runAt($start->addDays(20));

        $this->assertSame([], $this->hooksOf($person, $agreement));
    }

    public function test_a_person_under_18_and_each_guardian_are_told_by_their_own_notices_only_for_the_part_that_runs_out(): void
    {
        $this->turnOn();
        $start = CarbonImmutable::now();
        $agreement = $this->agreement(lifetimeDays: self::LIFETIME);
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(15);
        ['guardian' => $otherGuardian, 'minor' => $otherMinor] = $this->people->guardianAndMinor(15);
        $this->sign($agreement, $minor);
        $this->sign($agreement, $otherMinor, $otherGuardian);
        $this->travelTo($start->addDays(10));
        $this->sign($agreement, $minor, $guardian);
        $this->sign($agreement, $otherMinor);

        $this->runAt($start->addDays(20));

        $own = $this->hooksOf($minor, $agreement);
        $this->assertCount(1, $own);
        $this->assertSame([], $this->handOut($own[0]['id']), 'The notice to an adult goes to nobody here.');
        $toMinor = $this->handOut($own[0]['id'], AgreementNotices::SIGNATURE_EXPIRING_MINOR);
        $this->assertCount(1, $toMinor);
        $this->assertSame($minor->id, $toMinor[0]->recipient->person?->id);
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $this->dayOf($start->addDays(self::LIFETIME)))?->format('l, F j, Y');
        $title = $this->currentOf($agreement)->title;
        $this->assertSame("Hello {$minor->display_name}. Your signature of {$title} expires on {$date}. You and a parent or guardian sign it again. Sign it here: ".self::FRONTEND.'/portal/agreements/'.$agreement->public_id.'/versions/1', $this->filled(AgreementNotices::SIGNATURE_EXPIRING_MINOR, $toMinor[0]));
        $this->assertSame([], $this->handOut($own[0]['id'], AgreementNotices::SIGNATURE_EXPIRING_GUARDIAN), "The guardian's part expires later.");

        $other = $this->hooksOf($otherMinor, $agreement);
        $this->assertCount(1, $other);
        $this->assertSame([], $this->handOut($other[0]['id'], AgreementNotices::SIGNATURE_EXPIRING_MINOR), 'Their own part expires later.');
        $toGuardian = $this->handOut($other[0]['id'], AgreementNotices::SIGNATURE_EXPIRING_GUARDIAN);
        $this->assertCount(1, $toGuardian);
        $this->assertSame($otherGuardian->id, $toGuardian[0]->recipient->person?->id);
        $link = self::FRONTEND.'/portal/profile/children/'.$otherMinor->public_id.'/agreements/'.$agreement->public_id.'/versions/1';
        $this->assertSame("Hello {$otherGuardian->display_name}. The signature of {$title} for {$otherMinor->display_name} expires on {$date}. Sign it again for {$otherMinor->display_name} here: {$link}", $this->filled(AgreementNotices::SIGNATURE_EXPIRING_GUARDIAN, $toGuardian[0]));
    }

    public function test_a_person_whose_day_to_sign_again_by_comes_first_is_left_to_that_notice(): void
    {
        $this->turnOn();
        $start = CarbonImmutable::now();
        $agreement = $this->agreement(lifetimeDays: self::LIFETIME);
        $person = $this->people->person();
        $this->sign($agreement, $person);
        $this->travelTo($start->addDays(1));
        $this->repository->publish($agreement, 'The second text.', $this->dayOf($start->addDays(25)));

        $this->runAt($start->addDays(20));

        $this->assertSame([], $this->hooksOf($person, $agreement));
    }

    public function test_one_who_signs_again_before_the_notice_is_sent_is_told_nothing(): void
    {
        $this->turnOn();
        $start = CarbonImmutable::now();
        $agreement = $this->agreement(lifetimeDays: self::LIFETIME);
        $person = $this->people->person();
        $this->sign($agreement, $person);
        $this->runAt($start->addDays(20));
        $hooks = $this->hooksOf($person, $agreement);
        $this->assertCount(1, $hooks);

        $this->sign($agreement, $person);

        $this->assertSame([], $this->handOut($hooks[0]['id']));
    }

    public function test_turning_the_setting_off_after_a_run_and_before_the_notice_is_sent_sends_nothing(): void
    {
        $this->turnOn();
        $start = CarbonImmutable::now();
        $agreement = $this->agreement(lifetimeDays: self::LIFETIME);
        $person = $this->people->person();
        $this->sign($agreement, $person);
        $this->runAt($start->addDays(20));
        $hooks = $this->hooksOf($person, $agreement);
        $this->assertCount(1, $hooks);

        $this->settings->set(AgreementsSettings::EXPIRING_NOTICES_ENABLED, false);

        $this->assertSame([], $this->handOut($hooks[0]['id']));
    }

    public function test_the_days_ahead_take_1_to_90_and_the_job_runs_daily(): void
    {
        $check = $this->app->make(SettingChecks::class);
        $this->assertNotNull($check->problem(AgreementsSettings::EXPIRING_NOTICE_DAYS, 0));
        $this->assertNotNull($check->problem(AgreementsSettings::EXPIRING_NOTICE_DAYS, 91));
        $this->assertNull($check->problem(AgreementsSettings::EXPIRING_NOTICE_DAYS, 1));
        $this->assertNull($check->problem(AgreementsSettings::EXPIRING_NOTICE_DAYS, 90));

        $this->assertContains(AnnounceExpiringSignatures::class, $this->app->make(SchedulableJobs::class)->all());
        $events = array_values(array_filter($this->app->make(Schedule::class)->events(), static fn (Event $event): bool => $event->description === AnnounceExpiringSignatures::key()));
        $this->assertCount(1, $events);
        $this->assertSame('0 9 * * *', $events[0]->expression);
    }

    public function test_who_is_due_is_read_in_a_fixed_number_of_statements_for_many_people(): void
    {
        $start = CarbonImmutable::now();
        $agreement = $this->agreement(lifetimeDays: self::LIFETIME);
        $statements = [];
        $counted = 0;
        DB::listen(static function (QueryExecuted $query) use (&$counted): void {
            $counted++;
        });
        foreach ([2, 7] as $many) {
            $people = [];
            for ($index = 0; $index < $many; $index++) {
                $people[] = $person = $this->people->person();
                $this->sign($agreement, $person);
            }
            $at = $start->addDays(20);
            $counted = 0;
            $due = $this->signatures->expiringOfEach($people, $agreement, $at->toDateTimeImmutable(), $this->dayOf($at->addDays(14)));
            $statements[] = $counted;
            $this->assertCount($many, $due);
            $this->assertSame([AgreementSigner::Person], array_values($due)[0]['toSign']);
        }

        $this->assertSame($statements[0], $statements[1], 'Seven people are read in the statements two are.');
    }

    /**
     * Turn the notices on.
     */
    private function turnOn(): void
    {
        $this->settings->set(AgreementsSettings::EXPIRING_NOTICES_ENABLED, true);
    }

    /**
     * Run the announcement at a moment.
     *
     * @param  CarbonImmutable  $at  The moment.
     */
    private function runAt(CarbonImmutable $at): void
    {
        $this->travelTo($at);
        $this->app->make(ExpiringSignatureMoments::class)->announce();
    }

    /**
     * The day of a moment, in the organization's days.
     *
     * @param  CarbonImmutable  $at  The moment.
     */
    private function dayOf(CarbonImmutable $at): string
    {
        return $this->app->make(MembershipDays::class)->dayOf($at);
    }

    /**
     * The hooks `agreement.signatureExpiring` announced about a person and an agreement, in order.
     *
     * @param  Person  $person  The person.
     * @param  Document  $agreement  The agreement.
     * @return list<array{id: string, ids: array<string, mixed>, details: array<string, mixed>}>
     */
    private function hooksOf(Person $person, Document $agreement): array
    {
        $found = [];
        $rows = DB::table('hook_outbox')->where('name', HookName::AgreementSignatureExpiring->value)->whereRaw("ids->>'personId' = ?", [$person->public_id])->whereRaw("ids->>'documentId' = ?", [$agreement->public_id])->orderBy('id')->get();
        foreach ($rows as $row) {
            /** @var array<string, mixed> $ids */
            $ids = json_decode((string) $row->ids, true, 512, JSON_THROW_ON_ERROR);
            /** @var array<string, mixed> $facts */
            $facts = json_decode((string) $row->details, true, 512, JSON_THROW_ON_ERROR);
            // The database keeps the facts in an order of its own.
            ksort($facts);
            $found[] = ['id' => (string) $row->public_id, 'ids' => $ids, 'details' => $facts];
        }

        return $found;
    }

    /**
     * The long version of a notice's default body, filled with what a recipient was handed.
     *
     * @param  string  $key  The notice's key.
     * @param  NotificationTarget  $target  The recipient's values.
     */
    private function filled(string $key, NotificationTarget $target): string
    {
        $entry = $this->app->make(NotificationCatalogue::class)->find($key);
        $this->assertNotNull($entry);

        return $this->fill((string) $entry->defaultWording(WordingVersion::Long)->body, $target);
    }

    /**
     * The long version of a notice's default subject, filled with what a recipient was handed.
     *
     * @param  string  $key  The notice's key.
     * @param  NotificationTarget  $target  The recipient's values.
     */
    private function filledSubject(string $key, NotificationTarget $target): string
    {
        $entry = $this->app->make(NotificationCatalogue::class)->find($key);
        $this->assertNotNull($entry);

        return $this->fill((string) $entry->defaultWording(WordingVersion::Long)->subject, $target);
    }

    /**
     * A text with each of a recipient's values in its place.
     *
     * @param  string  $text  The text.
     * @param  NotificationTarget  $target  The recipient's values.
     */
    private function fill(string $text, NotificationTarget $target): string
    {
        $values = $target->values();

        return strtr($text, array_combine(array_map(static fn (string $name): string => '{'.$name.'}', array_keys($values)), array_values($values)));
    }

    /**
     * Run the notifications part's listener for one hook, as a worker does, and give what it handed the
     * notifier for one of the notices.
     *
     * @param  string  $hookId  The hook's public id.
     * @param  string  $key  The notice's key.
     * @return list<NotificationTarget>
     */
    private function handOut(string $hookId, string $key = AgreementNotices::SIGNATURE_EXPIRING): array
    {
        $outbox = $this->app->make(HookOutbox::class);
        $found = DB::transaction(static fn (): ?array => $outbox->lockForFanOut($hookId));
        $this->assertIsArray($found);
        $hook = $found['hook'];
        $before = count($this->notifier->sent);
        $this->actors->actingAs(FakeActorContext::job('queuedJob:hookListener'), function () use ($hook): bool {
            $this->app->make(SendHookNotifications::class)->handle($hook);

            return true;
        });

        return array_values(array_map(static fn (array $sent): NotificationTarget => $sent['target'], array_filter(array_slice($this->notifier->sent, $before), static fn (array $sent): bool => $sent['key'] === $key)));
    }
}
