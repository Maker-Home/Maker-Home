<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Services\Audit\MigrationWindow;
use App\Services\Notifications\NotificationPreferenceRepository;
use App\Services\Notifications\SequenceStepSends;
use App\Services\Notifications\TextConsentRepository;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The claims of a sequence's steps, and the reads of the choices part while its migration is pending
 * (docs/design.md NTF-4, D154; Database changes, code survives a pending migration): a step is claimed by
 * one run at a time, taken over once its claim lapses, let go for the next run, and never claimed once
 * sent or stopped; and while a table of the part is not there yet, no step waits, nobody may be texted
 * and nobody has chosen anything, so the job and the sender go on as before the part was there.
 */
final class SequenceStepSendsTest extends NotificationChoicesTestCase
{
    public function test_a_step_is_claimed_by_one_run_until_its_claim_lapses_or_is_let_go(): void
    {
        $sends = $this->app->make(SequenceStepSends::class);
        $now = CarbonImmutable::now();
        $row = $this->started($sends, $now);

        $first = $sends->claim($row['id'], $now);
        $second = $sends->claim($row['id'], $now->addSeconds(SequenceStepSends::CLAIM_SECONDS - 1));
        $listedWhileClaimed = $this->isWaiting($sends, $row['id'], $now);
        $takenOver = $sends->claim($row['id'], $now->addSeconds(SequenceStepSends::CLAIM_SECONDS));
        $sends->release($row['id']);
        $afterRelease = $sends->claim($row['id'], $now->addSeconds(SequenceStepSends::CLAIM_SECONDS + 1));

        $this->assertTrue($first);
        $this->assertFalse($second, 'A claim that has not lapsed holds the step for its run.');
        $this->assertFalse($listedWhileClaimed, 'A step another run holds is not listed as waiting.');
        $this->assertTrue($takenOver, 'A claim that lapsed is taken over.');
        $this->assertTrue($afterRelease, 'A claim let go is taken at once.');
    }

    public function test_a_step_sent_or_stopped_is_never_claimed_again_and_a_sent_step_writes_the_next(): void
    {
        $sends = $this->app->make(SequenceStepSends::class);
        $now = CarbonImmutable::now();
        $sent = $this->started($sends, $now);
        $stopped = $this->started($sends, $now);

        $this->assertTrue($sends->claim($sent['id'], $now));
        $sends->sent($sent, $sent['id'], $now, true);
        $this->assertTrue($sends->claim($stopped['id'], $now));
        $sends->stopped($stopped['id'], $now);
        $later = $now->addSeconds(SequenceStepSends::CLAIM_SECONDS + 1);

        $this->assertFalse($sends->claim($sent['id'], $later));
        $this->assertFalse($sends->claim($stopped['id'], $later));
        $this->assertSame(['sent', 'waiting'], $sends->statesOf($sent['sequenceKey'], $sent['subjectId']));
        $this->assertSame(['stopped'], $sends->statesOf($stopped['sequenceKey'], $stopped['subjectId']));
    }

    public function test_while_the_migration_is_pending_no_step_waits_nobody_may_be_texted_and_nobody_chose_anything(): void
    {
        $person = $this->knownPerson();
        $this->consent($person, $this->phone($person));
        $entry = $this->declareTextNotice();
        $sends = $this->app->make(SequenceStepSends::class);
        $this->started($sends, CarbonImmutable::now());

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                foreach (['notification_step_sends', 'text_consents', 'notification_preferences'] as $table) {
                    DB::statement("ALTER TABLE {$table} RENAME TO {$table}_pending");
                }
            });
            $consents = $this->app->make(TextConsentRepository::class);
            $choices = $this->app->make(NotificationPreferenceRepository::class);

            $this->assertSame([], $sends->waiting(CarbonImmutable::now(), 0, 10));
            $this->assertNull($consents->standing($person));
            $this->assertNull($consents->findNumber($person));
            $this->assertSame([], $choices->choicesOf($person));
            $this->assertNull($choices->choiceOf($person, $entry));
            $this->assertSame(1, (int) DB::selectOne('SELECT 1 AS one')->one, 'The transaction around the reads is still usable.');
        } finally {
            DB::rollBack();
        }
        $this->assertNotNull($this->app->make(TextConsentRepository::class)->standing($person));
    }

    /**
     * Start a sequence about a new record, and answer its first step's row.
     *
     * @param  SequenceStepSends  $sends  The claims.
     * @param  CarbonImmutable  $now  When it starts.
     * @return array{id: int, publicId: string, sequenceKey: string, subjectId: string, step: int, startedAt: CarbonImmutable, anchorAt: ?CarbonImmutable}
     */
    private function started(SequenceStepSends $sends, CarbonImmutable $now): array
    {
        $subject = $this->ids->next()->value;
        $this->assertTrue($sends->start('test.claimedSteps', $subject, $now));
        foreach ($sends->waiting($now, 0, 100000) as $row) {
            if ($row['subjectId'] === $subject) {
                return $row;
            }
        }
        $this->fail('The step that was started waits.');
    }

    /**
     * Whether a step is among those listed as waiting.
     *
     * @param  SequenceStepSends  $sends  The claims.
     * @param  int  $rowKey  The step's row key.
     * @param  CarbonImmutable  $now  The moment asked about.
     */
    private function isWaiting(SequenceStepSends $sends, int $rowKey, CarbonImmutable $now): bool
    {
        return in_array($rowKey, array_column($sends->waiting($now, $rowKey - 1, 1), 'id'), true);
    }
}
