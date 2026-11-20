<?php

declare(strict_types=1);

namespace Tests\Feature\Samples;

use App\Contracts\ActorContext;
use App\Contracts\Memberships\MembershipStandings;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Enums\Memberships\Standing;
use App\Enums\People\ContactPointType;
use App\Models\People\Person;
use App\Services\Settings\StoredSettings;
use App\Support\Audit\Actor;
use App\Support\Registrations\RegistrationSettings;
use Database\Fixtures\Samples\ChapterCount;
use Database\Fixtures\Samples\SampleAgreements;
use Database\Fixtures\Samples\SampleSetLoader;
use Database\Fixtures\Samples\SampleSize;
use Database\Fixtures\SettingFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\ApiTestCase;

/**
 * A member in grace on the day the set is loaded is past their grace three weeks on, since grace lasts
 * two weeks; where the size brings grace back, as the whole set on a developer's machine does, a load on
 * that later day brings them back into grace, their unpaid term voided and a new one begun as many days
 * before as on the first load, and a second load that day changes nothing more.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class SampleGraceTest extends ApiTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->asSystem(fn (): array => $this->app->make(SettingFixture::class)->set(RegistrationSettings::WAIVER_AGREEMENT, $this->app->make(SampleAgreements::class)->waiver()->public_id));
        $this->app->make(StoredSettings::class)->refresh();
    }

    #[Group('slow')]
    public function test_a_load_three_weeks_on_brings_the_member_in_grace_back_into_grace(): void
    {
        // The tests of a run share one database, so what a load on a later day writes is rolled back.
        DB::beginTransaction();
        try {
            $this->bringsBack();
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Load the set, move three weeks on, and load it again, twice.
     */
    private function bringsBack(): void
    {
        $size = new SampleSize(false, 8, 4, 4, false, true);
        $this->load($size);
        $this->assertSame(Standing::Grace, $this->standing());
        $this->travel(21)->days();
        $this->assertSame(Standing::Lapsed, $this->standing(), 'Grace has run out three weeks on.');

        $this->load($size);

        $this->assertSame(Standing::Grace, $this->standing(), 'The later load brings the member back into grace.');
        $invoices = DB::table('invoices')->count();
        $this->load($size);
        $this->assertSame($invoices, DB::table('invoices')->count(), 'A second load that day raises nothing more.');
        $this->assertSame(Standing::Grace, $this->standing());
    }

    /**
     * Load a size of the sample set as the command does.
     *
     * @param  SampleSize  $size  The size.
     * @return list<ChapterCount>
     */
    private function load(SampleSize $size): array
    {
        return $this->asSystem(fn (): array => $this->app->make(SampleSetLoader::class)->load($size));
    }

    /**
     * Where the sample member in grace stands now.
     */
    private function standing(): ?Standing
    {
        $key = DB::table('contact_points')->where('type', ContactPointType::Email->value)->where('value', 'ben.sample@example.org')->value('person_id');

        return $this->app->make(MembershipStandings::class)->personNow((new Person)->newQuery()->whereKey((int) $key)->sole())->standing;
    }

    /**
     * Run something as the system acting at a developer's request.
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
