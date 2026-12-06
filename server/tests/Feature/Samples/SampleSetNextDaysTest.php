<?php

declare(strict_types=1);

namespace Tests\Feature\Samples;

use App\Services\Settings\StoredSettings;
use App\Services\SignIn\SigningKeys;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\ApiTestCase;
use Tests\Support\Database\ClassDatabaseOfItsOwn;

/**
 * The small sample set loaded as of each of the next seven days: each load ends well, whatever day of the
 * week it falls on and whichever of the set's classes have ended by then. Each day's load is rolled back, so
 * each is a whole load into the class's empty database, as a first load on that day would be.
 *
 * Each day is a test of its own, so the integration suite, which deals each test of a slow class as a run
 * of its own, loads the seven days beside each other.
 *
 * It takes seconds, so it is in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class SampleSetNextDaysTest extends ApiTestCase
{
    use ClassDatabaseOfItsOwn;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $keys = $this->app->make(SigningKeys::class);
        if (! $keys->exist()) {
            $keys->make();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:5c::1']);
        $this->app->make(StoredSettings::class)->refresh();
    }

    public function test_a_load_as_of_one_day_on_ends_well(): void
    {
        $this->loadsWellAsOf(1);
    }

    public function test_a_load_as_of_two_days_on_ends_well(): void
    {
        $this->loadsWellAsOf(2);
    }

    public function test_a_load_as_of_three_days_on_ends_well(): void
    {
        $this->loadsWellAsOf(3);
    }

    public function test_a_load_as_of_four_days_on_ends_well(): void
    {
        $this->loadsWellAsOf(4);
    }

    public function test_a_load_as_of_five_days_on_ends_well(): void
    {
        $this->loadsWellAsOf(5);
    }

    public function test_a_load_as_of_six_days_on_ends_well(): void
    {
        $this->loadsWellAsOf(6);
    }

    public function test_a_load_as_of_seven_days_on_ends_well(): void
    {
        $this->loadsWellAsOf(7);
    }

    /**
     * Load the set as of a number of days on, rolled back after, and hold that the load ended well.
     *
     * @param  int  $days  How many days on.
     */
    private function loadsWellAsOf(int $days): void
    {
        $this->travelTo(now()->toImmutable()->addDays($days));
        DB::beginTransaction();
        try {
            [$exit, $output] = $this->runCommand('mh:db:load-samples');
        } finally {
            DB::rollBack();
        }

        $this->assertSame(0, $exit, "A load {$days} days on: {$output}");
        $this->assertStringContainsString('The sample set loaded in', $output);
    }
}
