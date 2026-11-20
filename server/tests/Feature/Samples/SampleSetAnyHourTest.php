<?php

declare(strict_types=1);

namespace Tests\Feature\Samples;

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\Settings\StoredSettings;
use App\Services\SignIn\SigningKeys;
use App\Services\SignInPages\SignInAccounts;
use App\Support\Audit\Actor;
use App\Support\Registrations\RegistrationSettings;
use App\Support\SignInPages\SampleAdmin;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\Samples\AreaSamples;
use Database\Fixtures\Samples\ClassRequestSamples;
use Database\Fixtures\Samples\CourseSamples;
use Database\Fixtures\Samples\OrganizationSamples;
use Database\Fixtures\Samples\PeopleSamples;
use Database\Fixtures\Samples\RegistrationSamples;
use Database\Fixtures\Samples\SampleAgreements;
use Database\Fixtures\Samples\SampleContext;
use Database\Fixtures\Samples\SampleSize;
use Database\Fixtures\SettingFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\ApiTestCase;

/**
 * The sample set loaded twice on one day, with the clock set early in the day and late in it, where the
 * organization is: the second load, a few minutes after the first, adds no row to any table, class
 * requests above all, and gives the second sample sign-in no second signature, role or membership, at
 * either hour. The chapter of class requests takes its askers in the set's own order, so a load that
 * finds the people in another order than a first load made them in asks nobody new. The clock is
 * stopped on one fixed day and never reads the machine's time, so a run proves each hour whatever day
 * and hour it is run at, and what a test writes is undone after it, so no other test finds a record
 * dated after its own clock.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class SampleSetAnyHourTest extends ApiTestCase
{
    /**
     * The fixed moment whose day the clock is stopped on, as seconds of the Unix epoch: after every moment
     * another test of the run loads the set at, so nothing found is dated after this test's clock.
     */
    private const string DAY = '@2100000000';

    /** How many addresses this class has handed out. */
    private static int $addresses = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
        $keys = $this->app->make(SigningKeys::class);
        if (! $keys->exist()) {
            $keys->make();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:5d:'.dechex(++self::$addresses).'::1']);
        $this->asSystem(fn (): array => $this->app->make(SettingFixture::class)->set(RegistrationSettings::WAIVER_AGREEMENT, $this->app->make(SampleAgreements::class)->waiver()->public_id));
        $this->app->make(StoredSettings::class)->refresh();
    }

    #[\Override]
    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    /**
     * The hours of the day the clock is set to, where the organization is.
     *
     * @return array<string, array{int, int}>
     */
    public static function hours(): array
    {
        return ['early in the day' => [0, 10], 'late in the day' => [23, 40]];
    }

    #[DataProvider('hours')]
    #[Group('slow')]
    public function test_a_second_load_on_the_same_day_adds_no_row_at_this_hour(int $hour, int $minute): void
    {
        $this->stopTheClockAt($hour, $minute);
        [$exit, $output] = $this->runCommand('mh:db:load-samples');
        $this->assertSame(0, $exit, $output);
        $before = $this->counts();
        $membership = $this->membershipCounts();
        $this->travel(2)->minutes();

        [$exit, $output] = $this->runCommand('mh:db:load-samples');

        $this->assertSame(0, $exit, $output);
        $this->assertSame($membership, $this->membershipCounts(), 'The second load gives the second sample sign-in nothing again.');
        $this->assertSame($before['class_requests'], $this->counts()['class_requests'], 'The second load asks for no class again.');
        $this->assertSame($before, $this->counts(), 'The second load adds nothing.');
    }

    #[DataProvider('hours')]
    public function test_the_class_requests_ask_nobody_new_whatever_order_the_people_are_found_in(int $hour, int $minute): void
    {
        $this->stopTheClockAt($hour, $minute);
        [$exit, $output] = $this->runCommand('mh:db:load-samples');
        $this->assertSame(0, $exit, $output);
        $before = DB::table('class_requests')->count();
        $now = CarbonImmutable::now()->toDateTimeImmutable();
        $size = SampleSize::small();
        $context = new SampleContext($size, $now, $now->modify('-'.($size->weeksWalked * 7).' days'));
        foreach ([OrganizationSamples::class, AreaSamples::class, CourseSamples::class, PeopleSamples::class, RegistrationSamples::class] as $chapter) {
            $this->assertSame(0, $this->app->make($chapter)->start($context), "{$chapter} finds what the load made.");
        }
        // A first load holds its people in the order it made them, which is not the roster's.
        krsort($context->people);

        $made = $this->asSystem(fn (): int => $this->app->make(ClassRequestSamples::class)->catchUp($context));

        $this->assertSame(0, $made, 'Nobody is asked to ask again.');
        $this->assertSame($before, DB::table('class_requests')->count());
    }

    /**
     * Stop the clock at an hour of the fixed day, where the organization is.
     *
     * @param  int  $hour  The hour.
     * @param  int  $minute  The minute.
     */
    private function stopTheClockAt(int $hour, int $minute): void
    {
        $zone = new \DateTimeZone($this->app->make(StoredSettings::class)->text(SystemSettings::ORGANIZATION_TIME_ZONE));
        $this->travelTo(CarbonImmutable::parse(self::DAY)->setTimezone($zone)->setTime($hour, $minute));
    }

    /**
     * The second sample sign-in's signatures, role grants and memberships, counted.
     *
     * @return array{agreement_signatures: int, role_grants: int, memberships: int}
     */
    private function membershipCounts(): array
    {
        $person = $this->app->make(SignInAccounts::class)->byAddress(SampleAdmin::MEMBERSHIP_ADDRESS);
        $this->assertNotNull($person, 'The load makes the second sample sign-in.');

        return [
            'agreement_signatures' => DB::table('agreement_signatures')->where('person_id', $person->id)->count(),
            'role_grants' => DB::table('role_grants')->where('person_id', $person->id)->count(),
            'memberships' => DB::table('memberships')->where('person_id', $person->id)->count(),
        ];
    }

    /**
     * The count of rows of every table.
     *
     * @return array<string, int>
     */
    private function counts(): array
    {
        $counts = [];
        foreach (DB::select("SELECT table_name FROM information_schema.tables WHERE table_schema = 'public' AND table_type = 'BASE TABLE' ORDER BY table_name") as $row) {
            $table = (string) $row->table_name;
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }

    /**
     * Do some work as the system.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $work  The work.
     * @return TResult
     */
    private function asSystem(\Closure $work): mixed
    {
        return $this->app->make(ActorContext::class)->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'sampleData'), $work);
    }
}
