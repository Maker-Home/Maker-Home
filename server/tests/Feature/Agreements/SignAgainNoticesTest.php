<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Contracts\Notifications\Notifier;
use App\Contracts\People\PersonMerger;
use App\Enums\Agreements\AgreementSignatureVoidReason;
use App\Enums\Catalogue\HookName;
use App\Enums\Notifications\WordingVersion;
use App\Jobs\Agreements\AnnounceSignAgain;
use App\Listeners\Notifications\SendHookNotifications;
use App\Models\Agreements\Agreement;
use App\Models\Agreements\AgreementSignatureVoid;
use App\Models\People\Person;
use App\Services\Agreements\AgreementAnnouncementsTable;
use App\Services\Agreements\AgreementNotices;
use App\Services\Agreements\AgreementReferenceHolder;
use App\Services\Agreements\SignAgainMoments;
use App\Services\Audit\MigrationWindow;
use App\Services\Hooks\HookOutbox;
use App\Services\Memberships\MembershipDays;
use App\Support\Memberships\MembershipFacts;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationTarget;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\SignInPages\RecordingNotifier;

/**
 * Telling and reminding a person asked to sign a new version of an agreement again by a day
 * (docs/design.md AGR-3, AGR-8, NTF-4, P6), in a time zone behind UTC: the hourly job announces
 * `agreement.signAgainDue` once when the version is published and once from the 7th day before the day,
 * or once only where it is first found inside those days, and nothing from the day; the person is told the
 * agreement, the day and a link to sign the current version; one who signs ahead, never signed, signed only
 * what was voided or ran out, is current by the new version, is under 18, or is asked by no day is told
 * nothing; the notice checks again at sending; a run's statements do not grow with the people; a merge
 * moves a claim; and before the migration the job finds nobody.
 */
final class SignAgainNoticesTest extends AgreementsTestCase
{
    /** The frontend's address the link is built on. */
    private const string FRONTEND = 'https://members.example.org';

    /** The hook's facts, in the order it announces them. */
    private const array FACTS = ['agreementKey', 'versionNumber', 'signAgainBy'];

    private RecordingNotifier $notifier;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->organizationBehindUtc();
        $this->settings->set(SystemSettings::FRONTEND_ADDRESS, self::FRONTEND);
        $this->notifier = new RecordingNotifier;
        $this->app->instance(Notifier::class, $this->notifier);
    }

    public function test_a_signer_of_the_earlier_version_is_told_once_reminded_once_from_the_7th_day_before_and_told_nothing_from_the_day(): void
    {
        $start = CarbonImmutable::now();
        $agreement = $this->agreement();
        $person = $this->people->person();
        $this->sign($agreement, $person);
        $day = $this->dayAhead(20);
        $this->book->publish($agreement, 'The second text.', $day);

        $this->runOn($start, 0);
        $this->assertSame([SignAgainMoments::ASKED], $this->momentsOf($person, $agreement));
        $hooks = $this->hooksOf($person, $agreement);
        $this->assertCount(1, $hooks);
        $this->assertSame(['personId' => $person->public_id], $hooks[0]['ids']);
        $this->assertSame(['agreementKey' => $agreement->key, 'versionNumber' => 2, 'signAgainBy' => $day], $hooks[0]['facts']);

        $told = $this->handOut($hooks[0]['id']);
        $this->assertCount(1, $told);
        $this->assertSame($person->id, $told[0]->recipient->person?->id);
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $day)?->format('l, F j, Y');
        $this->assertSame([$person->display_name, $agreement->name, $date, self::FRONTEND.'/portal/agreements/'.$agreement->key.'/versions/2'], [$told[0]->parameters['name'], $told[0]->parameters['agreement'], $told[0]->parameters['signAgainBy'], $told[0]->parameters['signLink']]);
        $entry = $this->app->make(NotificationCatalogue::class)->find(AgreementNotices::SIGN_AGAIN_DUE);
        $this->assertNotNull($entry);
        $this->assertFalse($entry->canBeTurnedOff);
        $long = $entry->defaultWording(WordingVersion::Long);
        $filled = static fn (?string $text): string => strtr((string) $text, array_combine(array_map(static fn (string $name): string => '{'.$name.'}', array_keys($told[0]->values())), array_values($told[0]->values())));
        $this->assertSame("Please sign the new version of {$agreement->name} by {$date}", $filled($long->subject));
        $this->assertStringEndsWith("is asked to sign it by {$date}. Your signature counts until then. Sign it here: ".self::FRONTEND.'/portal/agreements/'.$agreement->key.'/versions/2', $filled($long->body));

        $this->runOn($start, 0);
        $this->runOn($start, 12);
        $this->assertCount(1, $this->hooksOf($person, $agreement), 'A second run tells nothing, nor does one before the 7th day before.');
        $this->runOn($start, 13);
        $this->assertSame([SignAgainMoments::ASKED, SignAgainMoments::DUE_SOON], $this->momentsOf($person, $agreement), 'Reminded on the 7th day before.');
        $this->runOn($start, 19);
        $this->assertCount(2, $this->hooksOf($person, $agreement), 'Reminded once.');
        $this->runOn($start, 20);
        $this->runOn($start, 25);
        $this->assertCount(2, $this->hooksOf($person, $agreement), 'Nothing from the day.');
    }

    public function test_a_day_3_days_on_is_one_notice_due_soon(): void
    {
        $start = CarbonImmutable::now();
        $agreement = $this->agreement();
        $person = $this->people->person();
        $this->sign($agreement, $person);
        $this->book->publish($agreement, 'The second text.', $this->dayAhead(3));

        $this->runOn($start, 0);
        $this->runOn($start, 1);
        $this->runOn($start, 2);

        $this->assertSame([SignAgainMoments::DUE_SOON], $this->momentsOf($person, $agreement));
        $this->assertCount(1, $this->hooksOf($person, $agreement));
    }

    public function test_one_who_signs_ahead_is_not_reminded_and_is_sent_nothing_on_the_day(): void
    {
        $start = CarbonImmutable::now();
        $agreement = $this->agreement();
        $person = $this->people->person();
        $this->sign($agreement, $person);
        $this->book->publish($agreement, 'The second text.', $this->dayAhead(20));
        $this->runOn($start, 0);

        $this->travelTo($start->addDays(1));
        $this->sign($agreement, $person);
        $this->runOn($start, 13);
        $this->runOn($start, 20);

        $this->assertSame([SignAgainMoments::ASKED], $this->momentsOf($person, $agreement));
    }

    public function test_nobody_is_told_who_never_signed_signed_only_what_was_voided_or_ran_out_is_current_by_the_new_version_or_is_under_18_nor_where_no_version_holds_a_day(): void
    {
        $start = CarbonImmutable::now();
        $agreement = $this->agreement();
        $shortLived = $this->agreement(lifetimeDays: 5);
        $noDay = $this->agreement();
        $never = $this->people->person();
        $voided = $this->people->person();
        $ranOut = $this->people->person();
        $byNew = $this->people->person();
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor();
        $plain = $this->people->person();
        $this->sign($noDay, $never);
        $signature = $this->sign($agreement, $voided);
        DB::transaction(static function () use ($signature): void {
            (new AgreementSignatureVoid(['agreement_signature_id' => $signature->id, 'reason' => AgreementSignatureVoidReason::MergedRecord]))->save();
        });
        $this->sign($shortLived, $ranOut);
        $this->sign($agreement, $minor, $guardian);
        $this->sign($noDay, $plain);
        $this->book->publish($agreement, 'The second text.', $this->dayAhead(20));
        $this->book->publish($shortLived, 'The second text.', $this->dayAhead(20));
        $this->book->publish($noDay, 'The second text.');
        $this->sign($agreement, $byNew);

        $this->runOn($start, 6);
        $this->runOn($start, 14);

        foreach ([$never, $voided, $ranOut, $byNew, $minor, $guardian, $plain] as $person) {
            foreach ([$agreement, $shortLived, $noDay] as $ofIt) {
                $this->assertSame([], $this->hooksOf($person, $ofIt));
            }
        }
    }

    public function test_a_later_version_with_no_day_keeps_the_earlier_day_and_the_link_opens_the_current_version(): void
    {
        $start = CarbonImmutable::now();
        $agreement = $this->agreement();
        $person = $this->people->person();
        $this->sign($agreement, $person);
        $day = $this->dayAhead(20);
        $this->book->publish($agreement, 'The second text.', $day);
        $this->book->publish($agreement, 'The third text.');

        $this->runOn($start, 0);

        $hooks = $this->hooksOf($person, $agreement);
        $this->assertCount(1, $hooks);
        $this->assertSame(['agreementKey' => $agreement->key, 'versionNumber' => 2, 'signAgainBy' => $day], $hooks[0]['facts']);
        $this->assertSame(self::FRONTEND.'/portal/agreements/'.$agreement->key.'/versions/3', $this->handOut($hooks[0]['id'])[0]->parameters['signLink']);
    }

    public function test_the_notice_tells_nobody_who_signed_since_the_hook_nor_once_the_day_has_come(): void
    {
        $start = CarbonImmutable::now();
        $agreement = $this->agreement();
        $signer = $this->people->person();
        $waiter = $this->people->person();
        $this->sign($agreement, $signer);
        $this->sign($agreement, $waiter);
        $this->book->publish($agreement, 'The second text.', $this->dayAhead(3));
        $this->runOn($start, 0);

        $this->sign($agreement, $signer);
        $this->assertSame([], $this->handOut($this->hooksOf($signer, $agreement)[0]['id']), 'They signed between the hook and the notice.');
        $this->travelTo($start->addDays(3));
        $this->assertSame([], $this->handOut($this->hooksOf($waiter, $agreement)[0]['id']), 'The day has come.');
    }

    public function test_a_run_at_the_last_moment_before_the_day_tells_and_one_at_its_first_moment_does_not(): void
    {
        $agreement = $this->agreement();
        $person = $this->people->person();
        $this->sign($agreement, $person);
        $day = $this->dayAhead(3);
        $this->book->publish($agreement, 'The second text.', $day);
        $first = CarbonImmutable::createFromFormat('!Y-m-d', $day, $this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE));
        $this->assertInstanceOf(CarbonImmutable::class, $first);

        $this->travelTo($first);
        $this->app->make(SignAgainMoments::class)->announce();
        $this->assertSame([], $this->hooksOf($person, $agreement), 'From the first moment of the day, nobody is told.');
        $this->travelTo($first->subMicrosecond());
        $this->app->make(SignAgainMoments::class)->announce();
        $this->assertSame([SignAgainMoments::DUE_SOON], $this->momentsOf($person, $agreement));
    }

    public function test_a_runs_statements_do_not_grow_with_the_people(): void
    {
        $start = CarbonImmutable::now();
        $statements = [];
        $counted = 0;
        DB::listen(static function (QueryExecuted $query) use (&$counted): void {
            $counted += preg_match('/^select .*"agreement_(signatures|versions)"/i', $query->sql) === 1 ? 1 : 0;
        });
        foreach ([2, 7, 2] as $many) {
            $agreement = $this->agreement();
            for ($index = 0; $index < $many; $index++) {
                $this->sign($agreement, $this->people->person());
            }
            $this->book->publish($agreement, 'The second text.', $this->dayAhead(20));
            $counted = 0;
            $this->runOn($start, 0);
            $statements[] = $counted;
        }

        $this->assertSame($statements[1] - $statements[0], $statements[2] - $statements[1], 'An agreement of 7 people adds the statements one of 2 does.');
    }

    public function test_a_merge_moves_a_claim_and_drops_one_the_kept_person_has(): void
    {
        $start = CarbonImmutable::now();
        $both = $this->agreement();
        $mergedOnly = $this->agreement();
        $kept = $this->people->person();
        $merged = $this->people->person();
        $this->sign($both, $kept);
        $this->sign($both, $merged);
        $this->sign($mergedOnly, $merged);
        $this->book->publish($both, 'The second text.', $this->dayAhead(20));
        $this->book->publish($mergedOnly, 'The second text.', $this->dayAhead(20));
        $this->runOn($start, 0);

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->assertSame([SignAgainMoments::ASKED], $this->momentsOf($kept, $both), 'The merged person\'s claim said what the kept one\'s does.');
        $this->assertSame([SignAgainMoments::ASKED], $this->momentsOf($kept, $mergedOnly));
        $this->assertSame(0, DB::table('agreement_announcements')->where('person_id', $merged->id)->count());
        $this->runOn($start, 0);
        $this->assertSame([], $this->hooksOf($kept, $mergedOnly), 'The kept person is not told again of what the merged one was.');
    }

    public function test_before_the_migration_the_job_finds_nobody_and_a_merge_moves_nothing(): void
    {
        $agreement = $this->agreement();
        $person = $this->people->person();
        $other = $this->people->person();
        $this->sign($agreement, $person);
        $this->book->publish($agreement, 'The second text.', $this->dayAhead(20));

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('DROP TABLE agreement_announcements');
            });
            $this->app->instance(AgreementAnnouncementsTable::class, new AgreementAnnouncementsTable(DB::connection()));
            $this->app->forgetInstance(SignAgainMoments::class);
            $this->app->forgetInstance(AgreementReferenceHolder::class);

            $this->assertSame(0, $this->app->make(SignAgainMoments::class)->announce());
            $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($person, $other));
            $this->assertSame([], $this->hooksOf($person, $agreement));
        } finally {
            DB::rollBack();
            $this->app->forgetInstance(AgreementAnnouncementsTable::class);
        }
    }

    public function test_the_job_is_scheduled_hourly_and_may_be_scheduled_by_a_person(): void
    {
        $this->assertContains(AnnounceSignAgain::class, $this->app->make(SchedulableJobs::class)->all());
        $events = array_values(array_filter($this->app->make(Schedule::class)->events(), static fn (Event $event): bool => $event->description === AnnounceSignAgain::key()));
        $this->assertCount(1, $events);
        $this->assertSame('0 * * * *', $events[0]->expression);
        $agreement = $this->agreement();
        $person = $this->people->person();
        $this->sign($agreement, $person);
        $this->book->publish($agreement, 'The second text.', $this->dayAhead(20));

        $this->app->call([new AnnounceSignAgain, 'handle']);

        $this->assertCount(1, $this->hooksOf($person, $agreement));
    }

    /**
     * Run the announcement some days after a start, or now on the start's day.
     *
     * @param  CarbonImmutable  $start  The start.
     * @param  int  $days  How many days on.
     */
    private function runOn(CarbonImmutable $start, int $days): void
    {
        // On the first day the run comes after what the test did, so what it signed counts.
        $this->travelTo($days === 0 ? CarbonImmutable::now() : $start->addDays($days));
        $this->app->make(SignAgainMoments::class)->announce();
    }

    /**
     * A day some days from today, in the organization's days.
     *
     * @param  int  $days  How many days on.
     */
    private function dayAhead(int $days): string
    {
        return MembershipFacts::addDays($this->app->make(MembershipDays::class)->today(), $days);
    }

    /**
     * The moments claimed for a person and an agreement, in the order they were.
     *
     * @param  Person  $person  The person.
     * @param  Agreement  $agreement  The agreement.
     * @return list<string>
     */
    private function momentsOf(Person $person, Agreement $agreement): array
    {
        /** @var list<string> */
        return DB::table('agreement_announcements')->where('person_id', $person->id)->where('agreement_id', $agreement->id)->orderBy('id')->pluck('moment')->all();
    }

    /**
     * The hooks `agreement.signAgainDue` announced about a person and an agreement, in order.
     *
     * @param  Person  $person  The person.
     * @param  Agreement  $agreement  The agreement.
     * @return list<array{id: string, ids: array<string, mixed>, facts: array<string, mixed>}>
     */
    private function hooksOf(Person $person, Agreement $agreement): array
    {
        $found = [];
        $rows = DB::table('hook_outbox')->where('name', HookName::AgreementSignAgainDue->value)->whereRaw("ids->>'personId' = ?", [$person->public_id])->whereRaw("facts->>'agreementKey' = ?", [$agreement->key])->orderBy('id')->get();
        foreach ($rows as $row) {
            /** @var array<string, mixed> $ids */
            $ids = json_decode((string) $row->ids, true, 512, JSON_THROW_ON_ERROR);
            /** @var array<string, mixed> $facts */
            $facts = json_decode((string) $row->facts, true, 512, JSON_THROW_ON_ERROR);
            // The database keeps the facts in an order of its own.
            uksort($facts, static fn (string $one, string $other): int => array_search($one, self::FACTS, true) <=> array_search($other, self::FACTS, true));
            $found[] = ['id' => (string) $row->public_id, 'ids' => $ids, 'facts' => $facts];
        }

        return $found;
    }

    /**
     * Run the notifications part's listener for one hook, as a worker does, and give what it handed the
     * notifier for the notice.
     *
     * @param  string  $hookId  The hook's public id.
     * @return list<NotificationTarget>
     */
    private function handOut(string $hookId): array
    {
        $outbox = $this->app->make(HookOutbox::class);
        $found = DB::transaction(static fn (): ?array => $outbox->lockForFanOut($hookId));
        $this->assertIsArray($found);
        $hook = $found['hook'];
        $before = count($this->notifier->sent);
        $this->actors->actingAs(FakeActorContext::job('queuedJob:hookListener'), function () use ($hook): bool {
            $this->app->make(SendHookNotifications::class)->handle($hook);

            return true;
        });

        return array_values(array_map(static fn (array $sent): NotificationTarget => $sent['target'], array_filter(array_slice($this->notifier->sent, $before), static fn (array $sent): bool => $sent['key'] === AgreementNotices::SIGN_AGAIN_DUE)));
    }
}
