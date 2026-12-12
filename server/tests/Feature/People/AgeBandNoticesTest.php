<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\Notifications\Notifier;
use App\Contracts\People\GuardianshipRepository;
use App\Contracts\People\PersonAges;
use App\Contracts\People\PersonRepository;
use App\Enums\WorkingTable;
use App\Jobs\People\AnnounceAgeBandChanges;
use App\Jobs\People\SendAgeBandNotice;
use App\Models\People\Person;
use App\Services\People\AgeBandNotices;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationTarget;
use App\Support\People\NewPerson;
use App\Support\People\PeopleSettings;
use App\Support\People\UpdateDetailsRequest;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\Settings\SettingChecks;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Tests\Support\SignInPages\RecordingNotifier;

/**
 * The notice ahead of a birthday that moves a person into another age band (docs/design.md AGE-7, AGE-1,
 * AGE-2): the setting's days ahead, the person and each guardian are told once for each change of band
 * however often the job runs; a birthday that starts no band, one further off, and one today are not
 * told; at 18 the notice adds that each agreement is signed again; a birthday moved away since it was claimed tells nobody; and
 * the job is schedulable, daily.
 */
final class AgeBandNoticesTest extends PeopleTestCase
{
    private RecordingNotifier $notifier;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->notifier = new RecordingNotifier;
        $this->swap(Notifier::class, $this->notifier);
    }

    public function test_a_birthday_into_another_band_is_told_once_to_the_person_and_each_guardian(): void
    {
        $minor = $this->turning(16, 30);
        $guardian = $this->fixture->person(44);
        $other = $this->fixture->person(47);
        $this->assertTrue($this->app->make(GuardianshipRepository::class)->add($guardian, $minor));
        $this->assertTrue($this->app->make(GuardianshipRepository::class)->add($other, $minor));
        $records = $this->app->make(PersonRepository::class);
        $records->updateDetails($guardian, new UpdateDetailsRequest(displayName: 'Guardian Shown'));
        $records->updateDetails($minor, new UpdateDetailsRequest(displayName: 'Minor Shown'));

        $this->announce();
        $this->announce();

        $this->assertSame([16], $this->claimed($minor));
        $this->work($minor);
        $this->announce();
        $this->work($minor);

        $sent = $this->sentAbout($minor);
        $this->assertCount(3, $sent, 'The person and each of the two guardians, once.');
        $told = array_map(static fn (array $one): ?int => $one['target']->recipient->person?->id, $sent);
        $this->assertSame($minor->id, $told[0], 'The person first.');
        $this->assertEqualsCanonicalizing([$minor->id, $guardian->id, $other->id], $told);
        $parameters = $sent[(int) array_search($guardian->id, $told, true)]['target']->parameters;
        $this->assertSame(['Guardian Shown', 'Minor Shown', '16', '16 to 17', ''], [$parameters['name'], $parameters['person'], $parameters['age'], $parameters['band'], $parameters['signAgain']]);
        $this->assertSame(CarbonImmutable::instance($this->app->make(PersonAges::class)->today())->addDays(30)->format('l j F'), $parameters['day']);
        $this->assertSame(1, count(array_unique(array_map(static fn (array $one): string => $one['origin'], $sent))), 'One cause for the change of band.');
    }

    public function test_only_a_birthday_that_starts_a_band_within_the_days_and_after_today_is_claimed(): void
    {
        $inside = $this->turning(16, 30);
        $tomorrow = $this->turning(18, 1);
        $tooFar = $this->turning(16, 31);
        $today = $this->turning(16, 0);
        $noBand = $this->turning(17, 10);
        $adult = $this->turning(40, 5);
        $noBirthDate = $this->app->make(PersonRepository::class)->create(new NewPerson(legalName: 'Sample Person nobirth'.bin2hex(random_bytes(3)), dateOfBirth: null, email: 'nobirth-'.bin2hex(random_bytes(4)).'@example.org'));

        $this->announce();

        $this->assertSame([16], $this->claimed($inside));
        $this->assertSame([18], $this->claimed($tomorrow));
        foreach ([$tooFar, $today, $noBand, $adult, $noBirthDate] as $person) {
            $this->assertSame([], $this->claimed($person));
        }
    }

    public function test_at_18_the_notice_says_the_person_signs_the_agreement_again_as_an_adult_and_the_guardian_is_told(): void
    {
        $person = $this->turning(18, 12);
        $guardian = $this->fixture->person(50);
        $this->assertTrue($this->app->make(GuardianshipRepository::class)->add($guardian, $person));

        $this->announce();
        $this->work($person);

        $sent = $this->sentAbout($person);
        $this->assertCount(2, $sent);
        $this->assertSame(['18', '18 and over'], [$sent[0]['target']->parameters['age'], $sent[0]['target']->parameters['band']]);
        $this->assertStringContainsString('sign each agreement as an adult, so they sign again then', $sent[0]['target']->parameters['signAgain']);
    }

    public function test_the_setting_sets_how_many_days_ahead_and_is_at_least_one(): void
    {
        $person = $this->turning(16, 40);
        $this->announce();
        $this->assertSame([], $this->claimed($person));

        $this->settings->set(PeopleSettings::AGE_BAND_NOTICE_DAYS, 45);
        $this->announce();
        $this->assertSame([16], $this->claimed($person));

        $check = $this->app->make(SettingChecks::class);
        $this->assertNotNull($check->problem(PeopleSettings::AGE_BAND_NOTICE_DAYS, 0));
        $this->assertNull($check->problem(PeopleSettings::AGE_BAND_NOTICE_DAYS, 1));
    }

    public function test_a_birthday_moved_away_since_it_was_claimed_tells_nobody(): void
    {
        $person = $this->turning(16, 20);
        $this->announce();
        $this->assertSame([16], $this->claimed($person));

        $today = CarbonImmutable::instance($this->app->make(PersonAges::class)->today());
        $this->app->make(PersonRepository::class)->correctDateOfBirth($person, $today->addDays(90)->subYearsNoOverflow(16));
        $this->work($person);

        $this->assertSame([], $this->sentAbout($person));
    }

    public function test_a_birthday_on_29_february_comes_on_1_march_in_a_year_without_one(): void
    {
        $leap = (int) CarbonImmutable::now()->subYears(30)->format('Y');
        while (! checkdate(2, 29, $leap)) {
            $leap--;
        }
        $person = $this->bornOn(new \DateTimeImmutable(sprintf('%04d-02-29', $leap), new \DateTimeZone('UTC')));
        $notices = $this->app->make(AgeBandNotices::class);

        $this->assertSame(sprintf('%04d-03-01', $leap + 1), $notices->birthday($person, 1)?->format('Y-m-d'));
        $this->assertSame(sprintf('%04d-02-29', $leap + 4), $notices->birthday($person, 4)?->format('Y-m-d'));
    }

    public function test_the_notice_is_in_the_catalogue_and_cannot_be_switched_off_and_the_job_runs_daily(): void
    {
        $entry = $this->app->make(NotificationCatalogue::class)->find(AgeBandNotices::CHANGING);
        $this->assertNotNull($entry);
        $this->assertFalse($entry->canBeTurnedOff);
        $this->assertSame('age_band_announcements', WorkingTable::AgeBandAnnouncements->value);

        $this->assertContains(AnnounceAgeBandChanges::class, $this->app->make(SchedulableJobs::class)->all());
        $expression = null;
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            if ($event->description === AnnounceAgeBandChanges::key()) {
                $expression = $event->expression;
            }
        }
        $this->assertSame('0 0 * * *', $expression);
        $this->assertSame([], AnnounceAgeBandChanges::parameters());
    }

    /**
     * A person who turns an age some days from today.
     *
     * @param  int  $age  The age.
     * @param  int  $days  How many days from today.
     */
    private function turning(int $age, int $days): Person
    {
        $today = CarbonImmutable::instance($this->app->make(PersonAges::class)->today());

        return $this->bornOn($today->addDays($days)->subYearsNoOverflow($age));
    }

    /**
     * A person born on a day, with an address messages go to.
     *
     * @param  \DateTimeImmutable  $born  The day of birth.
     */
    private function bornOn(\DateTimeImmutable $born): Person
    {
        $tail = bin2hex(random_bytes(4));

        return $this->app->make(PersonRepository::class)->create(new NewPerson(legalName: "Sample Person {$tail}", dateOfBirth: $born, email: "person-{$tail}@example.org"));
    }

    /**
     * Run the daily job's work, as the scheduler does.
     */
    private function announce(): void
    {
        $this->app->make(AgeBandNotices::class)->announce();
    }

    /**
     * The ages claimed for a person, in order.
     *
     * @param  Person  $person  The person.
     * @return list<int>
     */
    private function claimed(Person $person): array
    {
        return array_values(array_map(static fn (mixed $turns): int => (int) $turns, DB::table('age_band_announcements')->where('subject_id', $person->public_id)->orderBy('turns')->pluck('turns')->all()));
    }

    /**
     * Work the notices waiting about a person, as the worker would.
     *
     * @param  Person  $person  The person.
     */
    private function work(Person $person): void
    {
        foreach (DB::table('jobs')->where('payload', 'like', '%SendAgeBandNotice%')->orderBy('id')->get(['id', 'payload']) as $row) {
            $command = unserialize((string) (json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? ''), ['allowed_classes' => [SendAgeBandNotice::class]]);
            if ($command instanceof SendAgeBandNotice && $command->personId === $person->public_id) {
                DB::table('jobs')->where('id', $row->id)->delete();
                $command->handle($this->app->make(AgeBandNotices::class));
            }
        }
    }

    /**
     * The notices sent about a person's birthday, in order.
     *
     * @param  Person  $person  The person.
     * @return list<array{key: string, target: NotificationTarget, origin: string}>
     */
    private function sentAbout(Person $person): array
    {
        return array_values(array_filter($this->notifier->sent, static fn (array $one): bool => $one['key'] === AgeBandNotices::CHANGING && str_contains($one['origin'], $person->public_id)));
    }
}
