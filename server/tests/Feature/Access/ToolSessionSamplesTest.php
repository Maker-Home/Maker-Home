<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Enums\Access\ToolSessionEndReason;
use App\Models\Access\AccessRecord;
use App\Models\Access\ToolSession;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Tools\Tools;
use App\Support\Access\ToolSessionState;
use Carbon\CarbonImmutable;
use Database\Fixtures\AccessBenchFixture;
use Database\Fixtures\Samples\SampleContext;
use Database\Fixtures\Samples\SampleSize;
use Database\Fixtures\Samples\ToolSessionSamples;
use Illuminate\Support\Facades\DB;
use Tests\Support\Database\ClassDatabaseOfItsOwn;

/**
 * The sample chapter of tool sessions (docs/design.md ACC-9): a sample person the one decider lets into a
 * sample tool is given a few sessions there over the past sixty days, each opened by an allowed record of
 * the bench reader's key at its start and each ended, none overlapping another at the tool; and a second
 * load adds nothing.
 */
final class ToolSessionSamplesTest extends AccessTestCase
{
    use ClassDatabaseOfItsOwn;

    public function test_a_person_let_into_a_sample_tool_is_given_ended_sessions_there_once(): void
    {
        $person = $this->states->inGoodStanding();
        $bench = $this->app->make(AccessBenchFixture::class);
        DB::transaction(function () use ($bench): void {
            $bench->reader();
            // A sample tool in no area asks no certification, so the decider lets a member in good standing in.
            $this->app->make(Tools::class)->create(AccessBenchFixture::PLACES['Textiles']['Sewing room'][0], null);
        });
        $key = $this->app->make(IntegrationKeyService::class)->liveKeyOf(AccessBenchFixture::KEY);
        $this->assertNotNull($key);
        $now = CarbonImmutable::now()->toDateTimeImmutable();
        $context = new SampleContext(SampleSize::small(), $now, $now->modify('-8 weeks'));
        $context->people = [0 => $person];
        $chapter = $this->app->make(ToolSessionSamples::class);

        $made = DB::transaction(static fn (): int => $chapter->catchUp($context));

        $sessions = $this->stored(ToolSession::class)->where('person_id', $person->id)->orderBy('started_at')->get()->all();
        $this->assertSame(3, $made);
        $this->assertCount(3, $sessions);
        $previous = null;
        foreach ($sessions as $session) {
            $this->assertSame($key->id, $session->integration_key_id);
            $this->assertFalse(ToolSessionState::of($session, $now)->open, 'None is open.');
            $this->assertTrue($session->started_at->greaterThan($now->modify('-61 days')));
            $opened = $this->stored(AccessRecord::class)->whereKey($session->opened_by_access_record_id)->sole();
            $this->assertSame([true, $person->id, $key->id, $session->tool_id], [$opened->allowed, $opened->person_id, $opened->integration_key_id, $opened->tool_id]);
            $this->assertTrue($opened->checked_at->equalTo($session->started_at));
            $this->assertContains($session->end_reason, [null, ToolSessionEndReason::Done, ToolSessionEndReason::ScannedOff, ToolSessionEndReason::TimeUp]);
            if ($session->end_reason === ToolSessionEndReason::ScannedOff) {
                $this->assertNotNull($session->ended_by_access_record_id);
            }
            if ($previous !== null && $previous->tool_id === $session->tool_id) {
                $this->assertTrue($session->started_at->greaterThanOrEqualTo($previous->ends_by), 'Two sessions at one tool never overlap.');
            }
            $previous = $session;
        }
        $this->assertSame(0, DB::transaction(static fn (): int => $chapter->catchUp($context)), 'A second load adds nothing.');
    }
}
