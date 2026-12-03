<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\Notifications\Notifier;
use App\Jobs\People\AnnounceExpiringProofs;
use App\Jobs\People\SendProofNotice;
use App\Models\People\Proof;
use App\Services\People\ProofNotices;
use App\Services\People\Proofs;
use App\Support\ActedBy;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationTarget;
use App\Support\People\PeopleSettings;
use App\Support\Scheduling\SchedulableJobs;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Tests\Support\SignInPages\RecordingNotifier;

/**
 * The notice before a proof for a lower price runs out (docs/design.md MEM-23, NTF-3, NTF-4): a proof that
 * holds and runs out within the setting's days is told once to the person who showed it, however often the
 * job runs; one further off is not; one ended since it was claimed tells nobody; a person may switch it
 * off; the job is schedulable, daily.
 */
final class ProofNoticesTest extends ProofsTestCase
{
    private RecordingNotifier $notifier;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->notifier = new RecordingNotifier;
        $this->app->instance(Notifier::class, $this->notifier);
    }

    public function test_a_proof_running_out_within_the_days_is_told_once_and_one_further_off_is_not(): void
    {
        $type = $this->proofType('Student ID '.$this->ids->next()->value);
        $person = $this->person();
        $soon = $this->proofOf($person, $type, $this->admin(), 10);
        $far = $this->proofOf($this->person(), $type, $this->admin(), 31);

        $this->announce();
        $this->announce();
        $this->work($soon);
        $this->work($far);

        $sent = $this->sentAbout($soon);
        $this->assertCount(1, $sent);
        $this->assertSame($person->id, $sent[0]['target']->recipient->person?->id);
        $this->assertSame($type->name, $sent[0]['target']->parameters['proofType']);
        $this->assertSame([], $this->sentAbout($far));
        $this->assertSame(1, DB::table('proof_expiry_announcements')->where('proof_id', $soon->public_id)->count());
    }

    public function test_a_proof_ended_after_it_was_claimed_tells_nobody(): void
    {
        $admin = $this->admin();
        $proof = $this->proofOf($this->person(), $this->proofType(), $admin, 5);
        $this->announce();

        $this->asSomeone(fn (): mixed => $this->app->make(Proofs::class)->end($proof, 'No longer enrolled', ActedBy::person($admin)));
        $this->work($proof);

        $this->assertSame([], $this->sentAbout($proof));
    }

    public function test_the_setting_sets_the_days_the_notice_may_be_switched_off_and_the_job_runs_daily(): void
    {
        $proof = $this->proofOf($this->person(), $this->proofType(), $this->admin(), 40);
        $this->announce();
        $this->assertSame(0, DB::table('proof_expiry_announcements')->where('proof_id', $proof->public_id)->count());
        $this->settings->set(PeopleSettings::PROOF_EXPIRING_NOTICE_DAYS, 45);
        $this->announce();
        $this->assertSame(1, DB::table('proof_expiry_announcements')->where('proof_id', $proof->public_id)->count());

        $this->assertTrue($this->app->make(NotificationCatalogue::class)->find(ProofNotices::EXPIRING)?->canBeTurnedOff);
        $this->assertContains(AnnounceExpiringProofs::class, $this->app->make(SchedulableJobs::class)->all());
        $expression = null;
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            if ($event->description === AnnounceExpiringProofs::key()) {
                $expression = $event->expression;
            }
        }
        $this->assertSame('0 0 * * *', $expression);
    }

    /**
     * Run the daily job's work, as the scheduler does.
     */
    private function announce(): void
    {
        $this->asSomeone(fn (): int => $this->app->make(ProofNotices::class)->announce());
    }

    /**
     * Work the notices waiting about a proof, as the worker would.
     *
     * @param  Proof  $proof  The proof.
     */
    private function work(Proof $proof): void
    {
        foreach (DB::table('jobs')->where('payload', 'like', '%SendProofNotice%')->orderBy('id')->get(['id', 'payload']) as $row) {
            $command = unserialize((string) (json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? ''), ['allowed_classes' => [SendProofNotice::class]]);
            if ($command instanceof SendProofNotice && $command->proofId === $proof->public_id) {
                DB::table('jobs')->where('id', $row->id)->delete();
                $command->handle($this->app->make(ProofNotices::class));
            }
        }
    }

    /**
     * The notices sent about a proof, in order.
     *
     * @param  Proof  $proof  The proof.
     * @return list<array{key: string, target: NotificationTarget, origin: string}>
     */
    private function sentAbout(Proof $proof): array
    {
        return array_values(array_filter($this->notifier->sent, static fn (array $one): bool => $one['key'] === ProofNotices::EXPIRING && str_contains($one['origin'], $proof->public_id)));
    }
}
