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
 * week it falls on and whichever of the set's classes have ended by then. The tests of a run share one
 * database and the clock only moves forward, so each day's load is rolled back and leaves the run's
 * database as it was.
 *
 * It takes seconds, so it is in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class SampleSetNextDaysTest extends ApiTestCase
{
    use ClassDatabaseOfItsOwn;

    /** How many days ahead the set is loaded as of. */
    private const int DAYS = 7;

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

    #[Group('slow')]
    public function test_a_load_as_of_each_of_the_next_seven_days_ends_well(): void
    {
        $start = now()->toImmutable();
        for ($day = 1; $day <= self::DAYS; $day++) {
            $this->travelTo($start->addDays($day));
            DB::beginTransaction();
            try {
                [$exit, $output] = $this->runCommand('mh:db:load-samples');
            } finally {
                DB::rollBack();
            }

            $this->assertSame(0, $exit, "A load {$day} days on: {$output}");
            $this->assertStringContainsString('The sample set loaded in', $output);
        }
    }
}
