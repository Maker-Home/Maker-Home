<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\Recovery\RecoveryCaseRepository;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Recovery\RecoveryCaseStatus;
use App\Jobs\Billing\VoidEndedTerms;
use App\Jobs\Recovery\RetryFailedCharges;
use App\Models\Ledger\InvoiceLine;
use App\Models\Memberships\GraceExtension;
use App\Models\Memberships\Membership;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Billing\EndedTerms;
use App\Services\Billing\RenewalCases;
use App\Services\Memberships\GraceExtensionWriter;
use App\Services\Memberships\MembershipDays;
use App\Services\Recovery\RecoveryReader;
use App\Services\Recovery\RecoveryRetries;
use App\Support\ActedBy;
use App\Support\Billing\BillingDay;
use App\Support\Payments\ChargeFollowUps;
use App\Support\Refusal;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FakeActorContext;

/**
 * The billing schedule and a case of a failed renewal while an admin's extension of grace holds
 * (docs/design.md PAY-26, PAY-16, PAY-21, PAY-22, MEM-6): the schedule raises nothing more and charges
 * nothing more for the term already owed, the case is retried on its days and on no other, each retry
 * charging the same invoice once, and the case stays open past the plan's grace because the membership is
 * still in grace; the day after the extension's last it lapses and the case ends. Nothing is charged
 * twice and nothing is owed by the extension itself. A membership already lapsed is refused an extension,
 * whether or not the job that voids ended terms has run, and nothing more is retried.
 *
 * Its test takes seconds, so it is in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class GraceExtensionBillingTest extends BillingTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->forgetInstance(RecoveryCaseRepository::class);
        $this->app->forgetInstance(RenewalCases::class);
        $this->app->make(ChargeFollowUps::class)->add(PaymentsChargeOrigin::RecoveryRetry, function (Charge $charge): void {
            $this->app->make(RecoveryRetries::class)->followUp($charge);
        });
    }

    #[Group('slow')]
    public function test_during_an_extension_the_schedule_raises_nothing_more_the_case_is_retried_on_its_days_once_each_and_it_ends_after_the_extension(): void
    {
        $today = $this->billingToday();
        $billingDay = new BillingDay($today);
        $payer = $this->payer('tryAgainLater');
        $membership = $this->paidMembership($payer, $this->planOf(), $today, MembershipTermDays::lastOf($billingDay, $today));
        $due = $billingDay->monthsAfter($today, 1);
        $this->onDay($due);
        $this->runHour();
        [$case] = $this->app->make(RecoveryReader::class)->openCasesOf($payer->id);
        $this->assertSame([InvoiceLineType::MembershipTerm, $membership->public_id], [$case->type, $case->for_record]);
        $renewals = count($this->renewals($payer));
        $until = MembershipTermDays::after($due, 25);
        $extended = $this->app->make(GraceExtensionWriter::class)->extend($membership, ActedBy::person($this->people->person()), $until, 'Will pay when the paycheck clears.');
        $this->assertInstanceOf(GraceExtension::class, $extended);
        $this->assertCount(1, $this->charges($payer, PaymentsChargeOrigin::Renewal), 'Extending charges nothing.');

        for ($day = 1; $day <= 25; $day++) {
            $this->onDay(MembershipTermDays::after($due, $day));
            $this->runHour();
            $this->runRetries();
        }

        $this->assertCount($renewals, $this->renewals($payer), 'The schedule raises no other invoice for the term owed.');
        $this->assertCount(1, $this->charges($payer, PaymentsChargeOrigin::Renewal), 'The renewal is charged once.');
        $retries = $this->charges($payer, PaymentsChargeOrigin::RecoveryRetry);
        $this->assertCount(2, $retries, 'Retried on day 3 and day 7 alone.');
        $this->assertSame([MembershipTermDays::after($due, 3), MembershipTermDays::after($due, 7)], array_map(static fn (Charge $charge): string => $charge->created_at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d'), $retries));
        $this->assertSame(MembershipStatus::Grace, $this->getOwnStatus($membership), 'Past the plan\'s grace, still in grace.');
        $this->assertNotSame(RecoveryCaseStatus::Ended, $this->app->make(RecoveryReader::class)->standing($case), 'The case does not end while the grace is extended.');
        $line = $this->stored(InvoiceLine::class)->where('type', InvoiceLineType::MembershipTerm->value)->where('for_record', $membership->public_id)->orderByDesc('id')->firstOrFail();
        $this->assertFalse($this->app->make(EndedTerms::class)->hasEnded($line), 'Its term can still be paid.');

        $this->onDay(MembershipTermDays::after($due, 26));
        $this->runHour();
        $this->runRetries();

        $this->assertSame(MembershipStatus::Lapsed, $this->getOwnStatus($membership));
        $this->assertSame(RecoveryCaseStatus::Ended, $this->app->make(RecoveryReader::class)->standing($case));
        $this->assertCount(1, $this->charges($payer, PaymentsChargeOrigin::Renewal));
        $this->assertCount(2, $this->charges($payer, PaymentsChargeOrigin::RecoveryRetry));
    }

    #[Group('slow')]
    public function test_an_extension_of_a_membership_already_lapsed_is_refused_whether_or_not_its_term_was_voided(): void
    {
        foreach ([true, false] as $voided) {
            $today = $this->billingToday();
            $billingDay = new BillingDay($today);
            $payer = $this->payer('tryAgainLater');
            $membership = $this->paidMembership($payer, $this->planOf(), $today, MembershipTermDays::lastOf($billingDay, $today));
            $due = $billingDay->monthsAfter($today, 1);
            $this->onDay($due);
            $this->runHour();
            [$case] = $this->app->make(RecoveryReader::class)->openCasesOf($payer->id);
            for ($day = 1; $day <= 10; $day++) {
                $this->onDay(MembershipTermDays::after($due, $day));
                $this->runHour();
                $this->runRetries();
            }
            if ($voided) {
                $this->actors->actingAs(FakeActorContext::job(VoidEndedTerms::key()), fn (): mixed => $this->app->call([new VoidEndedTerms, 'handle']));
                $this->work();
            }
            $caseBefore = $this->app->make(RecoveryReader::class)->standing($case);
            $retries = count($this->charges($payer, PaymentsChargeOrigin::RecoveryRetry));

            $refused = $this->app->make(GraceExtensionWriter::class)->extend($membership, ActedBy::person($this->people->person()), MembershipTermDays::after($due, 30), 'Will pay when the paycheck clears.');

            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame(RefusalCode::NotInGrace, $refused->code, $voided ? 'Voided.' : 'Not voided.');
            for ($day = 11; $day <= 14; $day++) {
                $this->onDay(MembershipTermDays::after($due, $day));
                $this->runHour();
                $this->runRetries();
            }
            $this->assertSame(MembershipStatus::Lapsed, $this->getOwnStatus($membership));
            $this->assertSame($caseBefore, $this->app->make(RecoveryReader::class)->standing($case), 'The case stands as it did.');
            $this->assertCount($retries, $this->charges($payer, PaymentsChargeOrigin::RecoveryRetry), 'Nothing more is retried.');
            $this->assertSame(0, $this->stored(GraceExtension::class)->where('membership_id', $membership->id)->count());
            $this->travelBack();
        }
    }

    /**
     * A membership's own standing now.
     *
     * @param  Membership  $membership  The membership.
     */
    private function getOwnStatus(Membership $membership): MembershipStatus
    {
        return $this->app->make(MembershipStatuses::class)->getOwnStatusesAt([$membership], $this->app->make(MembershipDays::class)->now())[$membership->id];
    }

    /**
     * A payer's charges of one origin, the oldest first.
     *
     * @param  Person  $payer  The payer.
     * @param  PaymentsChargeOrigin  $origin  The origin.
     * @return list<Charge>
     */
    private function charges(Person $payer, PaymentsChargeOrigin $origin): array
    {
        return array_values($this->stored(Charge::class)->where('person_id', $payer->id)->where('origin', $origin->value)->orderBy('id')->get()->all());
    }

    /**
     * Run the job that orders the retries due, as the scheduler does, and carry out what it ordered.
     */
    private function runRetries(): void
    {
        $this->actors->actingAs(FakeActorContext::job(RetryFailedCharges::key()), fn (): mixed => $this->app->call([new RetryFailedCharges, 'handle']));
        $this->work();
    }
}
