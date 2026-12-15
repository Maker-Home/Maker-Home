<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentReports;
use App\Enums\Integrations\PaymentDisputeState;
use App\Enums\Integrations\PaymentReportType;
use App\Enums\Registrations\PrerequisiteCancelReason;
use App\Jobs\Registrations\CancelPrerequisitesNotPassed;
use App\Jobs\Registrations\CancelPrerequisitesNotPassedNow;
use App\Jobs\Registrations\SendRegistrationNotice;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Registrations\CertificationNotEarnedTaskList;
use App\Services\Registrations\CertificationsOnTheWay;
use App\Services\Registrations\RegistrationNotices;
use App\Services\Registrations\Registrations;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionRepository;
use App\Support\Memberships\Money;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Wording;
use App\Support\Registrations\RegistrationSettings;
use App\Support\Sessions\ProgramDetails;
use App\Support\Sessions\SessionTermsSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * A prerequisite class not passed (docs/design.md CERT-5): when the earlier session's attendance is submitted
 * without the person's completion, and a session of the granting program that ends in time is open and the
 * later class starts after the window, the person is told until when they have to register for one, with
 * the classes; a seat in one keeps the later registration, which then rests on it. When the window passes
 * without one, when no class is open, and when the later session starts within the window, the system cancels
 * the later registration as its own act, gives back by the class's own terms, announces
 * `registration.canceled`, tells the person why, and is named as nobody on the audit trail. A cancel the
 * payment company refuses, as for a dispute, leaves the registration standing as an item of the task list of
 * certifications not earned. The job cancels nothing twice.
 */
final class PrerequisiteWindowTest extends OnItsWayTestCase
{
    public function test_a_window_is_given_with_the_classes_open_and_a_seat_in_one_keeps_the_later_registration(): void
    {
        [$earlierProgram, $earlier, $other, $later, $member, $resting] = $this->resting();

        $this->submit($earlier);
        $submittedAt = CarbonImmutable::now()->toDateTimeImmutable();
        $this->workAfterSubmitting([$resting]);

        $this->assertNull($this->stored(Registration::class)->whereKey($resting->id)->sole()->canceled_at, 'The window stands.');
        $this->assertNull($this->item($resting), 'The system settles it, so it is no item.');
        $told = $this->sentOf(RegistrationNotices::NOT_EARNED, $resting);
        $this->assertCount(1, $told);
        $days = $this->app->make(SessionDays::class);
        $book = $this->app->make(SessionRepository::class);
        $deadline = $days->local($submittedAt->modify('+24 hours'))->format('l j F \a\t g:i a');
        $this->assertSame($deadline, $told[0]->parameters['deadline']);
        $this->assertSame($this->programName($earlierProgram), $told[0]->parameters['program']);
        $this->assertStringStartsWith($book->rulesOf($other)->title.', '.$days->local($other->starts_at)->format('l j F \a\t g:i a'), $told[0]->parameters['classes']);
        $this->assertStringContainsString('/sessions/'.$other->public_id, $told[0]->parameters['classes']);
        $wording = $this->wordingOf(RegistrationNotices::NOT_EARNED);
        $this->assertStringContainsString('You have until {deadline} to register for another class of {program} that ends before it starts:', $wording);
        $this->assertStringContainsString('the registration for {event} will be canceled on {deadline}, and refunded by its cancellation policy.', $wording);

        $this->registrations->registered($other, $member);
        $this->travelTo(CarbonImmutable::instance($submittedAt)->addHours(25));
        $this->runTheJob();

        $this->assertNull($this->stored(Registration::class)->whereKey($resting->id)->sole()->canceled_at, 'The seat in another class keeps it.');
        $rests = $this->app->make(CertificationsOnTheWay::class)->restsOn([$resting])[$resting->id];
        $this->assertSame($this->registrationOf($other, $member)->id, $rests[0]->earlier->registration->id, 'It now rests on the new seat.');
        $this->assertNull($this->item($resting));
    }

    public function test_when_the_window_passes_the_system_cancels_it_with_the_policys_share_tells_the_person_and_does_it_once(): void
    {
        $this->settings->set(SessionTermsSettings::CANCEL_HOURS_BEFORE, 24 * 30);
        $this->settings->set(SessionTermsSettings::CANCELLATION_FEE_PERCENT, 60);
        [, $earlier, , $later, $member, $resting] = $this->resting(2000);

        $this->submit($earlier);
        $submittedAt = CarbonImmutable::now();
        $this->workAfterSubmitting([$resting]);
        $this->travelTo($submittedAt->addHours(23));
        $this->runTheJob();
        $this->assertNull($this->stored(Registration::class)->whereKey($resting->id)->sole()->canceled_at, 'Not before the window ends.');

        $this->travelTo($submittedAt->addHours(24)->addMinute());
        $this->runTheJob();
        $this->runTheJob();
        $this->workAfterSubmitting([$resting]);

        $canceled = $this->stored(Registration::class)->whereKey($resting->id)->sole();
        $this->assertNotNull($canceled->canceled_at);
        $this->assertNull($canceled->canceled_by_person_id, 'The system canceled it.');
        $this->assertSame(Registrations::PREREQUISITE_NOT_PASSED, $canceled->cancel_reason);
        $amounts = array_map(static fn (mixed $amount): int => (int) $amount, $this->stored(RefundOrder::class)->where('person_id', $member->id)->pluck('amount')->all());
        $this->assertSame([800], $amounts, 'Past the deadline, its forty percent, once.');
        $this->assertSame(1, $this->hooksOf('registration.canceled', $resting->public_id));
        $entry = DB::table('audit_entries')->where('record_public_id', $resting->public_id)->where('action', 'updated')->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame('system', (string) $entry->actor_type);
        $told = $this->sentOf(RegistrationNotices::NOT_PASSED_CANCELED, $resting);
        $this->assertCount(1, $told, 'Told once.');
        $book = $this->app->make(SessionRepository::class);
        $this->assertSame($book->rulesOf($earlier)->title, $told[0]->parameters['earlier']);
        $this->assertSame(PrerequisiteCancelReason::WindowPassed->words($this->programNameOf($earlier), $book->rulesOf($later)->title), $told[0]->parameters['because']);
        $this->assertSame('By its cancellation policy, $8.00 is being refunded to the card it was paid with.', $told[0]->parameters['givenBack']);
        $this->assertNull($this->item($resting), 'Canceled, it is no item.');
    }

    public function test_with_no_class_open_the_later_registration_is_canceled_at_once_and_no_window_is_told(): void
    {
        $earlierProgram = $this->program();
        $safety = $this->grants($earlierProgram);
        $earlier = $this->classOf($earlierProgram, 3);
        $later = $this->classOf($this->program(requires: $safety), 10);
        $member = $this->member();
        $this->registrations->registered($earlier, $member);
        $this->register($member, $later, $this->signedIn(person: $member)[1])->assertStatus(201);
        $resting = $this->registrationOf($later, $member);

        $this->submit($earlier);
        $this->workAfterSubmitting([$resting]);

        $this->assertNotNull($this->stored(Registration::class)->whereKey($resting->id)->sole()->canceled_at, 'Canceled right after the submission.');
        $this->assertSame([], $this->sentOf(RegistrationNotices::NOT_EARNED, $resting), 'No window to tell of.');
        $told = $this->sentOf(RegistrationNotices::NOT_PASSED_CANCELED, $resting);
        $this->assertCount(1, $told);
        $this->assertSame(PrerequisiteCancelReason::NoClass->words($this->programName($earlierProgram), $this->app->make(SessionRepository::class)->rulesOf($later)->title), $told[0]->parameters['because']);
        $this->assertSame('Nothing was paid for it, so there is nothing to refund.', $told[0]->parameters['givenBack']);
    }

    public function test_a_later_class_within_the_window_is_canceled_at_once_though_a_class_is_open(): void
    {
        $earlierProgram = $this->program();
        $safety = $this->grants($earlierProgram);
        $earlier = $this->classOf($earlierProgram, 3);
        $this->classOf($earlierProgram, 3, 19);
        $later = $this->classOf($this->program(requires: $safety), 4, 10);
        $member = $this->member();
        $this->registrations->registered($earlier, $member);
        $this->register($member, $later, $this->signedIn(person: $member)[1])->assertStatus(201);
        $resting = $this->registrationOf($later, $member);

        $this->submit($earlier);
        $this->workAfterSubmitting([$resting]);

        $this->assertNotNull($this->stored(Registration::class)->whereKey($resting->id)->sole()->canceled_at);
        $told = $this->sentOf(RegistrationNotices::NOT_PASSED_CANCELED, $resting);
        $this->assertCount(1, $told);
        $this->assertSame(PrerequisiteCancelReason::TooSoon->words($this->programName($earlierProgram), $this->app->make(SessionRepository::class)->rulesOf($later)->title), $told[0]->parameters['because']);
    }

    public function test_a_cancel_refused_for_a_dispute_leaves_the_registration_standing_as_an_item(): void
    {
        $earlierProgram = $this->program();
        $safety = $this->grants($earlierProgram);
        $earlier = $this->classOf($earlierProgram, 3);
        $later = $this->classOf($this->program(2000, $safety), 10);
        $member = $this->member();
        $this->registrations->registered($earlier, $member);
        $this->register($member, $later, $this->signedIn(person: $member)[1])->assertStatus(201);
        $this->work();
        $resting = $this->registrationOf($later, $member);
        $this->dispute($this->stored(Charge::class)->where('person_id', $member->id)->orderBy('id')->firstOrFail());

        $this->submit($earlier);
        $this->workAfterSubmitting([$resting]);
        $this->runTheJob();

        $this->assertNull($this->stored(Registration::class)->whereKey($resting->id)->sole()->canceled_at, 'The dispute decides.');
        $this->assertNotNull($this->item($resting), 'What the system cannot settle is an admin\'s.');
        $this->assertSame([], $this->sentOf(RegistrationNotices::NOT_PASSED_CANCELED, $resting));
    }

    public function test_a_seat_taken_in_the_window_whose_class_is_then_canceled_leaves_an_item_and_no_cancel(): void
    {
        [, $earlier, $other, , $member, $resting] = $this->resting();
        $this->submit($earlier);
        $submittedAt = CarbonImmutable::now();
        $this->workAfterSubmitting([$resting]);
        $this->travelTo($submittedAt->addHours(2));
        $this->registrations->registered($other, $member);
        $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->cancel($other, 'The instructor is away.'));

        $this->travelTo($submittedAt->addHours(25));
        $this->runTheJob();

        $this->assertNull($this->stored(Registration::class)->whereKey($resting->id)->sole()->canceled_at, 'The system leaves it to an admin.');
        $this->assertNotNull($this->item($resting));
    }

    public function test_a_chain_goes_together_each_given_back_by_its_own_terms_and_the_notice_names_each(): void
    {
        $this->settings->set(SessionTermsSettings::CANCEL_HOURS_BEFORE, 24);
        $first = $this->program();
        $one = $this->grants($first);
        $second = $this->program(2000, $one);
        $two = $this->grants($second);
        $firstSession = $this->classOf($first, 3);
        $secondSession = $this->classOf($second, 10);
        $thirdSession = $this->classOf($this->program(1500, $two), 17);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $this->registrations->registered($firstSession, $member);
        foreach ([$secondSession, $thirdSession] as $session) {
            $this->register($member, $session, $as)->assertStatus(201);
            $this->work();
        }
        $middle = $this->registrationOf($secondSession, $member);
        $last = $this->registrationOf($thirdSession, $member);

        $this->submit($firstSession);
        $this->workAfterSubmitting([$middle, $last]);

        foreach ([$middle, $last] as $registration) {
            $this->assertNotNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->canceled_at, $registration->public_id);
            $this->assertSame(1, $this->hooksOf('registration.canceled', $registration->public_id));
        }
        $amounts = array_map(static fn (mixed $amount): int => (int) $amount, $this->stored(RefundOrder::class)->where('person_id', $member->id)->orderBy('amount')->pluck('amount')->all());
        $this->assertSame([1500, 2000], $amounts, 'Each in full, before its own deadline.');
        $told = $this->sentOf(RegistrationNotices::NOT_PASSED_CANCELED, $middle);
        $this->assertCount(1, $told);
        $this->assertSame('The registration for '.$this->app->make(SessionRepository::class)->rulesOf($thirdSession)->title.', which needed it, was canceled with it. By its cancellation policy, $15.00 is being refunded to the card it was paid with.', $told[0]->parameters['withIt']);
    }

    /**
     * A member with a seat in an earlier session, another session of its program open on day 6, and a later
     * registration on day 10 that rests on the seat.
     *
     * @param  int  $laterPrice  The later session's price, in minor units, paid with the member's saved card.
     * @return array{0: ProgramDetails, 1: Session, 2: Session, 3: Session, 4: Person, 5: Registration}
     */
    private function resting(int $laterPrice = 0): array
    {
        $this->settings->set(RegistrationSettings::PREREQUISITE_WINDOW_HOURS, 24);
        $earlierProgram = $this->program();
        $safety = $this->grants($earlierProgram);
        $earlier = $this->classOf($earlierProgram, 3);
        $other = $this->classOf($earlierProgram, 6);
        $later = $this->classOf($this->program($laterPrice, $safety), 10);
        $member = $this->member();
        $this->registrations->registered($earlier, $member);
        $this->register($member, $later, $this->signedIn(person: $member)[1])->assertStatus(201);
        $this->work();

        return [$earlierProgram, $earlier, $other, $later, $member, $this->registrationOf($later, $member)];
    }

    /**
     * Run the hourly job as the built-in schedule runs it.
     */
    private function runTheJob(): void
    {
        $before = $this->actors->current();
        $this->actors->forget();
        try {
            $this->app->call([new CancelPrerequisitesNotPassed, 'handle']);
        } finally {
            if ($before !== null) {
                $this->actors->actAs($before);
            }
        }
    }

    /**
     * Work the payments' queue, then, as the worker would, the jobs pushed after an attendance was submitted
     * and the notices about some registrations, the oldest first, until none is left.
     *
     * @param  list<Registration>  $about  The registrations whose notices are sent.
     */
    private function workAfterSubmitting(array $about): void
    {
        $this->work();
        $ids = array_map(static fn (Registration $registration): string => $registration->public_id, $about);
        $classes = [SendRegistrationNotice::class, CancelPrerequisitesNotPassedNow::class];
        do {
            $worked = false;
            foreach (DB::table('jobs')->where(static function (QueryBuilder $query): void {
                $query->where('payload', 'like', '%SendRegistrationNotice%')->orWhere('payload', 'like', '%CancelPrerequisitesNotPassedNow%');
            })->orderBy('id')->get(['id', 'payload']) as $row) {
                $command = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
                $job = is_string($command) ? unserialize($command, ['allowed_classes' => $classes]) : null;
                if ($job instanceof SendRegistrationNotice && ! in_array($job->registrationId, $ids, true)) {
                    continue;
                }
                DB::table('jobs')->where('id', $row->id)->delete();
                if ($job instanceof SendRegistrationNotice || $job instanceof CancelPrerequisitesNotPassedNow) {
                    $handle = [$job, 'handle'];
                    $this->actors->actingAs(FakeActorContext::job('queuedJob'), fn (): mixed => $this->app->call($handle));
                    $worked = true;
                }
            }
            $this->work();
        } while ($worked);
    }

    /**
     * What each notice of a key about a registration was sent with, in order.
     *
     * @param  string  $key  The notice's key.
     * @param  Registration  $registration  The registration.
     * @return list<NotificationTarget>
     */
    private function sentOf(string $key, Registration $registration): array
    {
        $targets = [];
        foreach ($this->notifier->sent as $sent) {
            if ($sent['key'] === $key && str_contains((string) $sent['origin'], $registration->public_id)) {
                $targets[] = $sent['target'];
            }
        }

        return $targets;
    }

    /**
     * The words of a notice as the catalogue holds them.
     *
     * @param  string  $key  The notice's key.
     */
    private function wordingOf(string $key): string
    {
        foreach (RegistrationNotices::entries() as $entry) {
            if ($entry->key === $key) {
                return implode("\n", array_map(static fn (Wording $wording): string => $wording->body, $entry->defaults));
            }
        }
        $this->fail($key);
    }

    /**
     * A program's name.
     *
     * @param  ProgramDetails  $program  The program.
     */
    private function programName(ProgramDetails $program): string
    {
        return (string) $this->stored(Program::class)->where('public_id', $program->id)->value('name');
    }

    /**
     * The name of a class's program.
     *
     * @param  Session  $session  The class.
     */
    private function programNameOf(Session $session): string
    {
        return (string) $this->stored(Program::class)->whereKey($session->program_id)->value('name');
    }

    /**
     * The task list's item of a registration, while it is one.
     *
     * @param  Registration  $registration  The registration.
     */
    private function item(Registration $registration): mixed
    {
        return $this->app->make(CertificationNotEarnedTaskList::class)->find($registration->publicId());
    }

    /**
     * Record a dispute of a charge opened, as its payment company reports it.
     *
     * @param  Charge  $charge  The charge.
     */
    private function dispute(Charge $charge): void
    {
        $reference = (string) $charge->provider_reference;
        DB::transaction(function () use ($reference, $charge): void {
            $this->app->make(PaymentReports::class)->record($this->plugin, new PaymentReport(PaymentReportType::Dispute, str_replace('fake-ch-', 'fake-dp-', $reference), new \DateTimeImmutable('-1 hour'), chargeProviderReference: $reference, amount: new Money($charge->amount, $charge->currency), disputeStatus: PaymentDisputeState::Opened));
        });
    }
}
