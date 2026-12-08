<?php

declare(strict_types=1);

namespace Tests\Feature\Violations;

use App\Contracts\Notifications\Notifier;
use App\Jobs\Violations\SendViolationNotice;
use App\Models\Violations\Violation;
use App\Services\Violations\ViolationNotices;
use App\Services\Violations\Violations;
use App\Support\ActedBy;
use App\Support\Notifications\NotificationTarget;
use Illuminate\Support\Facades\DB;
use Tests\Support\SignInPages\RecordingNotifier;

/**
 * The notices to a person (docs/design.md VIO-6): sent where the type tells the person, carrying the type, the
 * day, the words for the person and the day it stops counting, and never the admins' words or who recorded it;
 * nothing where the type tells nobody; and the withdrawal told the same way.
 */
final class ViolationNoticesTest extends ViolationsTestCase
{
    private RecordingNotifier $notifier;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->notifier = new RecordingNotifier;
        $this->app->instance(Notifier::class, $this->notifier);
    }

    public function test_a_told_violation_is_told_to_the_person_without_the_admins_words_and_its_withdrawal_too(): void
    {
        $person = $this->person();
        $violation = $this->violationOf($person, $this->violationType(1, 365, true));

        $this->work($violation);
        $sent = $this->sentAbout($violation, ViolationNotices::RECORDED);
        $this->assertCount(1, $sent);
        $this->assertSame($person->id, $sent[0]['target']->recipient->person?->id);
        $this->assertSame('Please stay with the lathe.', $sent[0]['target']->secrets['words']);
        $carried = json_encode([$sent[0]['target']->parameters, $sent[0]['target']->secrets], JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('lathe', $carried);
        $this->assertStringNotContainsString('unattended', $carried, 'The admins\' words are not carried.');
        $this->assertSame(['name', 'organization'], array_keys($sent[0]['target']->parameters), 'It names nobody who recorded it.');
        $this->assertSame(['violationType', 'day', 'words', 'countsUntil'], array_keys($sent[0]['target']->secrets), 'What tells of the violation is secret, so no kept copy holds it.');

        $this->asSomeone(fn (): mixed => $this->app->make(Violations::class)->withdraw($violation, 'Mistaken.', ActedBy::system()));
        $this->work($violation);
        $this->assertCount(1, $this->sentAbout($violation, ViolationNotices::WITHDRAWN));
    }

    public function test_a_violation_whose_type_tells_nobody_sends_nothing(): void
    {
        $violation = $this->violationOf($this->person(), $this->violationType(1, 365, false));

        $this->work($violation);

        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%'.$violation->public_id.'%')->count());
        $this->assertSame([], $this->sentAbout($violation, ViolationNotices::RECORDED));
    }

    /**
     * Run the notices pushed for a violation.
     *
     * @param  Violation  $violation  The violation.
     */
    private function work(Violation $violation): void
    {
        foreach (DB::table('jobs')->where('payload', 'like', '%SendViolationNotice%')->orderBy('id')->get(['id', 'payload']) as $row) {
            $command = unserialize((string) (json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? ''), ['allowed_classes' => [SendViolationNotice::class]]);
            if ($command instanceof SendViolationNotice && $command->violationId === $violation->public_id) {
                DB::table('jobs')->where('id', $row->id)->delete();
                $command->handle($this->app->make(ViolationNotices::class));
            }
        }
    }

    /**
     * The notices of one key sent about a violation.
     *
     * @param  Violation  $violation  The violation.
     * @param  string  $key  The notice.
     * @return list<array{key: string, target: NotificationTarget, origin: string}>
     */
    private function sentAbout(Violation $violation, string $key): array
    {
        return array_values(array_filter($this->notifier->sent, static fn (array $one): bool => $one['key'] === $key && str_contains($one['origin'], $violation->public_id)));
    }
}
