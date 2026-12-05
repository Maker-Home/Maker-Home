<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\Notifications\Notifier;
use App\Jobs\People\AnnounceExpiringAffiliations;
use App\Jobs\People\SendAffiliationNotice;
use App\Models\People\Affiliation;
use App\Services\People\AffiliationNotices;
use App\Services\People\Affiliations;
use App\Support\ActedBy;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationTarget;
use App\Support\People\PeopleSettings;
use App\Support\Scheduling\SchedulableJobs;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Tests\Support\SignInPages\RecordingNotifier;

/**
 * The notice before an affiliation for a lower price runs out (docs/design.md MEM-23, NTF-3, NTF-4): an affiliation that
 * holds and runs out within the setting's days is told once to the person who holds it, however often the
 * job runs; one further off is not; one ended since it was claimed tells nobody; a person may switch it
 * off; the job is schedulable, daily.
 */
final class AffiliationNoticesTest extends AffiliationsTestCase
{
    private RecordingNotifier $notifier;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->notifier = new RecordingNotifier;
        $this->app->instance(Notifier::class, $this->notifier);
    }

    public function test_an_affiliation_running_out_within_the_days_is_told_once_and_one_further_off_is_not(): void
    {
        $type = $this->affiliationType('Student '.$this->ids->next()->value);
        $person = $this->person();
        $soon = $this->affiliationOf($person, $type, $this->admin(), 10);
        $far = $this->affiliationOf($this->person(), $type, $this->admin(), 31);

        $this->announce();
        $this->announce();
        $this->work($soon);
        $this->work($far);

        $sent = $this->sentAbout($soon);
        $this->assertCount(1, $sent);
        $this->assertSame($person->id, $sent[0]['target']->recipient->person?->id);
        $this->assertSame($type->name, $sent[0]['target']->parameters['affiliationType']);
        $this->assertSame([], $this->sentAbout($far));
        $this->assertSame(1, DB::table('affiliation_expiry_announcements')->where('affiliation_id', $soon->public_id)->count());
    }

    public function test_an_affiliation_ended_after_it_was_claimed_tells_nobody(): void
    {
        $admin = $this->admin();
        $affiliation = $this->affiliationOf($this->person(), $this->affiliationType(), $admin, 5);
        $this->announce();

        $this->asSomeone(fn (): mixed => $this->app->make(Affiliations::class)->end($affiliation, 'No longer enrolled', ActedBy::person($admin)));
        $this->work($affiliation);

        $this->assertSame([], $this->sentAbout($affiliation));
    }

    public function test_the_setting_sets_the_days_the_notice_may_be_switched_off_and_the_job_runs_daily(): void
    {
        $affiliation = $this->affiliationOf($this->person(), $this->affiliationType(), $this->admin(), 40);
        $this->announce();
        $this->assertSame(0, DB::table('affiliation_expiry_announcements')->where('affiliation_id', $affiliation->public_id)->count());
        $this->settings->set(PeopleSettings::AFFILIATION_EXPIRING_NOTICE_DAYS, 45);
        $this->announce();
        $this->assertSame(1, DB::table('affiliation_expiry_announcements')->where('affiliation_id', $affiliation->public_id)->count());

        $this->assertTrue($this->app->make(NotificationCatalogue::class)->find(AffiliationNotices::EXPIRING)?->canBeTurnedOff);
        $this->assertContains(AnnounceExpiringAffiliations::class, $this->app->make(SchedulableJobs::class)->all());
        $expression = null;
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            if ($event->description === AnnounceExpiringAffiliations::key()) {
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
        $this->asSomeone(fn (): int => $this->app->make(AffiliationNotices::class)->announce());
    }

    /**
     * Work the notices waiting about an affiliation, as the worker would.
     *
     * @param  Affiliation  $affiliation  The affiliation.
     */
    private function work(Affiliation $affiliation): void
    {
        foreach (DB::table('jobs')->where('payload', 'like', '%SendAffiliationNotice%')->orderBy('id')->get(['id', 'payload']) as $row) {
            $command = unserialize((string) (json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? ''), ['allowed_classes' => [SendAffiliationNotice::class]]);
            if ($command instanceof SendAffiliationNotice && $command->affiliationId === $affiliation->public_id) {
                DB::table('jobs')->where('id', $row->id)->delete();
                $command->handle($this->app->make(AffiliationNotices::class));
            }
        }
    }

    /**
     * The notices sent about an affiliation, in order.
     *
     * @param  Affiliation  $affiliation  The affiliation.
     * @return list<array{key: string, target: NotificationTarget, origin: string}>
     */
    private function sentAbout(Affiliation $affiliation): array
    {
        return array_values(array_filter($this->notifier->sent, static fn (array $one): bool => $one['key'] === AffiliationNotices::EXPIRING && str_contains($one['origin'], $affiliation->public_id)));
    }
}
