<?php

declare(strict_types=1);

namespace Tests\Unit\Recovery;

use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\TextNotice;
use App\Enums\Recovery\RecoveryCause;
use App\Services\Recovery\RecoveryNotices;
use PHPUnit\Framework\TestCase;

/**
 * The notices and sequences of recovery (docs/design.md PAY-21, PAY-23, PAY-24, MSG-9, NTF-3, NTF-4, D94,
 * R178): only the payment problem may go by text; none may be switched off; each names the check that its
 * reason still holds; every notice about a case carries its link as a secret, and a request to save a
 * method carries none; a case's sequence widens from an email on its first day; and what the member is
 * asked to do follows why the payment failed.
 */
final class RecoveryNoticesTest extends TestCase
{
    public function test_only_the_payment_problem_goes_by_text_and_none_is_switched_off(): void
    {
        $texted = [];
        foreach (RecoveryNotices::entries() as $entry) {
            $this->assertFalse($entry->canBeTurnedOff, $entry->key);
            $this->assertNotNull($entry->reason, $entry->key);
            $this->assertStringStartsWith('recovery.', $entry->key);
            if ($entry->uses(Channel::Text)) {
                $texted[] = $entry->key;
            }
        }

        $this->assertSame([TextNotice::PaymentProblem->value], $texted);
    }

    public function test_a_notice_about_a_case_carries_its_link_as_a_secret_and_a_request_to_save_a_method_its_address(): void
    {
        $secrets = [];
        foreach (RecoveryNotices::entries() as $entry) {
            $secrets[$entry->key] = $entry->secretParameters;
        }

        $this->assertSame(['payLink'], $secrets[RecoveryNotices::PAYMENT_FAILED]);
        $this->assertSame(['payLink'], $secrets[RecoveryNotices::PAYMENT_PROBLEM]);
        $this->assertSame(['payLink'], $secrets[RecoveryNotices::FINAL_NOTICE]);
        $this->assertSame([], $secrets[RecoveryNotices::FINAL_NOTICE_HOUSEHOLD]);
        $this->assertSame([], $secrets[RecoveryNotices::COME_BACK]);
        $this->assertSame(['address'], $secrets[RecoveryNotices::METHOD_REQUESTED], 'Its address may be the link that saves a method.');
        $this->assertSame([], $secrets[RecoveryNotices::METHOD_SAVED]);
    }

    public function test_a_case_s_sequence_widens_from_an_email_on_its_first_day(): void
    {
        foreach (RecoveryNotices::sequences() as $sequence) {
            $first = $sequence->defaultSteps[0];
            $this->assertSame(0, $first->afterDays, $sequence->key);
            $this->assertSame([Channel::Email], $first->channels, $sequence->key);
            $before = 0;
            foreach ($sequence->defaultSteps as $step) {
                $this->assertGreaterThanOrEqual($before, count($step->channels), $sequence->key);
                $before = count($step->channels);
            }
        }
        $this->assertSame(RecoveryNotices::DUES, RecoveryNotices::sequenceOf(InvoiceLineType::MembershipTerm));
        $this->assertSame(RecoveryNotices::SERVICE, RecoveryNotices::sequenceOf(InvoiceLineType::ServiceTerm));
        $this->assertSame(RecoveryNotices::DONATION, RecoveryNotices::sequenceOf(InvoiceLineType::Donation));
        $this->assertTrue(RecoveryNotices::carriesLink(RecoveryNotices::DUES));
        $this->assertFalse(RecoveryNotices::carriesLink(RecoveryNotices::COME_BACK_SEQUENCE));
        $this->assertFalse(RecoveryNotices::carriesLink(RecoveryNotices::METHOD_REQUEST));
    }

    public function test_what_the_member_is_asked_follows_the_latest_failure(): void
    {
        $later = RecoveryNotices::whatToDo(RecoveryCause::TryAgainLater, null);

        $this->assertSame($later, RecoveryNotices::whatToDo(RecoveryCause::CompanyFault, null), 'A company fault is retried as try again later is.');
        $this->assertNotSame($later, RecoveryNotices::whatToDo(RecoveryCause::TryAgainLater, PaymentFailureReason::NeverWorks), 'A retry that found the method never works asks for another.');
        $this->assertNotSame(RecoveryNotices::whatToDo(RecoveryCause::NeverWorks, null), RecoveryNotices::whatToDo(RecoveryCause::PayerMustAct, null), 'The payer must act has words of its own.');
        $this->assertNotSame($later, RecoveryNotices::whatToDo(RecoveryCause::NoSavedMethod, null));
    }
}
