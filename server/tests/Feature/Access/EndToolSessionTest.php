<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Enums\Access\ToolSessionEndReason;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\RateLimitClass;
use App\Support\Access\ToolSessionState;
use App\Support\RateLimits\RateLimitSettings;
use Carbon\CarbonImmutable;

/**
 * A reader's end of a tool session it opened, `POST /toolSessions/{toolSessionId}/end` (docs/design.md
 * ACC-8, ACC-9, ACC-24, SEC-7), the clock stopped: the opener ends it for each reason and for `done` where
 * none is sent, answered 204 with no body; a repeat changes nothing and is answered the same; another
 * key's call, a person's token and an id that names nothing are each not found, alike, and each counts
 * towards the key's failure limit, past which the key is answered `overLimit`; a moment from the reader is
 * brought between the start and the earlier of now and the limit; a scan off and a moment that is not one
 * are malformed; and an end heard after the limit is taken and reported, at the limit.
 */
final class EndToolSessionTest extends ToolSessionsTestCase
{
    public function test_the_opener_ends_it_for_each_reason_and_for_done_where_none_is_sent(): void
    {
        $tool = $this->tool();
        $reader = $this->readerAt($tool);
        foreach (['done' => ToolSessionEndReason::Done, 'timeUp' => ToolSessionEndReason::TimeUp, 'idle' => ToolSessionEndReason::Idle, 'stopped' => ToolSessionEndReason::Stopped, '' => ToolSessionEndReason::Done] as $sent => $reason) {
            $id = (string) $this->scan($this->states->inGoodStanding(), $reader)->assertJsonPath('allowed', true)->json('sessionId');
            $this->travel(10)->minutes();

            $answer = $this->end($id, $reader['headers'], $sent === '' ? [] : ['reason' => $sent])->assertStatus(204);

            $this->assertSame('', (string) $answer->getContent());
            $session = $this->storedSession($id);
            $this->assertSame($reason, $session->end_reason);
            $this->assertTrue($session->ended_at?->equalTo(CarbonImmutable::now()));
            $this->assertTrue($session->end_reported_at?->equalTo(CarbonImmutable::now()));
            $this->assertNull($session->ended_by_access_record_id);
            $this->assertFalse($this->readTool($tool)->json('inUse'));
        }
    }

    public function test_a_repeat_changes_nothing_and_is_answered_the_same(): void
    {
        $reader = $this->readerAt($this->tool());
        $id = (string) $this->scan($this->states->inGoodStanding(), $reader)->json('sessionId');
        $this->end($id, $reader['headers'], ['reason' => 'idle'])->assertStatus(204);
        $first = $this->storedSession($id)->toArray();
        $this->travel(5)->minutes();

        $this->end($id, $reader['headers'], ['reason' => 'stopped'])->assertStatus(204);

        $this->assertSame($first, $this->storedSession($id)->toArray());
    }

    public function test_another_keys_call_a_persons_token_and_an_unknown_id_are_each_not_found_alike(): void
    {
        $tool = $this->tool();
        $reader = $this->readerAt($tool);
        $other = $this->readerAt($tool);
        $id = (string) $this->scan($this->states->inGoodStanding(), $reader)->json('sessionId');

        $answers = [
            $this->end($id, $other['headers'])->assertStatus(404),
            $this->end($id, $this->manager['headers'])->assertStatus(404),
            $this->end($this->ids->next()->value, $reader['headers'])->assertStatus(404),
        ];

        foreach ($answers as $answer) {
            $this->assertSame('notFound', $answer->json('error.code'));
            $this->assertSame($answers[0]->json('error.message'), $answer->json('error.message'));
        }
        $this->assertNull($this->storedSession($id)->ended_at, 'Nobody but its opener ends it.');
    }

    public function test_each_not_found_counts_towards_the_keys_failure_limit(): void
    {
        $this->assertSame(40, $this->settings->integer(RateLimitSettings::failuresPerMinute(RateLimitClass::AccessCheck)));
        $tool = $this->tool();
        $reader = $this->readerAt($tool);
        $guesser = $this->readerAt($tool);
        $id = (string) $this->scan($this->states->inGoodStanding(), $reader)->json('sessionId');
        $this->travelTo(CarbonImmutable::now()->startOfMinute());

        foreach (range(1, 40) as $guess) {
            $this->end($guess % 2 === 0 ? $id : $this->ids->next()->value, $guesser['headers'])->assertStatus(404);
        }

        $this->end($id, $guesser['headers'])->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->check($this->codeOf($this->states->inGoodStanding()), $guesser['headers'])->assertStatus(429);
        $this->end($id, $reader['headers'])->assertStatus(204);
    }

    public function test_the_readers_moment_is_brought_between_the_start_and_the_earlier_of_now_and_the_limit(): void
    {
        $reader = $this->readerAt($this->tool(['sessionSeconds' => 3600]));
        $ended = [];
        foreach (['early' => '-1 hour', 'late' => '+3 hours', 'ahead' => '+30 minutes', 'inside' => '+5 minutes'] as $name => $offset) {
            $started = CarbonImmutable::now();
            $id = (string) $this->scan($this->states->inGoodStanding(), $reader)->json('sessionId');
            $this->travel(20)->minutes();
            $this->end($id, $reader['headers'], ['endedAt' => $started->modify($offset)->utc()->format('Y-m-d\TH:i:s\Z')])->assertStatus(204);
            $ended[$name] = [$this->storedSession($id)->ended_at?->getTimestamp(), $started->getTimestamp()];
            $this->travel(2)->hours();
        }

        $this->assertSame($ended['early'][1], $ended['early'][0], 'Before its start is its start.');
        $this->assertSame($ended['ahead'][1] + 1200, $ended['ahead'][0], 'Ahead of now is now.');
        $this->assertSame($ended['inside'][1] + 300, $ended['inside'][0], 'A moment between stands.');
        $this->assertSame($ended['late'][1] + 1200, $ended['late'][0], 'Past its limit and now is now.');
    }

    public function test_an_end_after_the_limit_is_taken_and_reported_at_the_limit(): void
    {
        $reader = $this->readerAt($this->tool(['sessionSeconds' => 600]));
        $started = CarbonImmutable::now();
        $id = (string) $this->scan($this->states->inGoodStanding(), $reader)->json('sessionId');
        $this->travel(2)->hours();

        $this->end($id, $reader['headers'], ['reason' => 'timeUp'])->assertStatus(204);

        $session = $this->storedSession($id);
        $this->assertTrue($session->ended_at?->equalTo($started->addSeconds(600)));
        $this->assertTrue($session->end_reported_at?->equalTo(CarbonImmutable::now()));
        $state = ToolSessionState::of($session, CarbonImmutable::now());
        $this->assertSame([false, true, ToolSessionEndReason::TimeUp, 600], [$state->open, $state->endReported, $state->endReason, $state->seconds]);
    }

    public function test_a_scan_off_and_a_moment_that_is_not_one_are_malformed(): void
    {
        $reader = $this->readerAt($this->tool());
        $id = (string) $this->scan($this->states->inGoodStanding(), $reader)->json('sessionId');

        foreach ([['reason' => 'scannedOff'], ['reason' => 'later'], ['endedAt' => 'yesterday'], ['endedAt' => 1700000000], ['note' => 'x']] as $body) {
            $this->end($id, $reader['headers'], $body)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        }

        $this->assertNull($this->storedSession($id)->ended_at);
    }

    public function test_a_caller_without_the_check_is_refused_and_the_answer_is_not_stored(): void
    {
        $reader = $this->readerAt($this->tool());
        $id = (string) $this->scan($this->states->inGoodStanding(), $reader)->json('sessionId');
        $viewer = $this->admin([Area::Members->value => Level::View])['headers'];

        $this->end($id, $viewer)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->end($id, $reader['headers'])->assertStatus(204)->assertHeader('Cache-Control', 'no-store');
    }
}
