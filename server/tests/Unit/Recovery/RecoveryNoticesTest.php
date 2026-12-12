<?php

declare(strict_types=1);

namespace Tests\Unit\Recovery;

use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\TextNotice;
use App\Enums\Notifications\Timing;
use App\Enums\Recovery\RecoveryCause;
use App\Services\Recovery\RecoveryNotices;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\TextNoticeGuard;
use App\Support\Notifications\Wording;
use PHPUnit\Framework\TestCase;

/**
 * The notices and sequences of recovery (docs/design.md PAY-21, PAY-23, PAY-24, MSG-9, NTF-3, NTF-4, D94,
 * R178): only the payment problem and the final notice may go by text, and the boot check refuses a text
 * for any other key; none may be switched off; each names the check that its
 * reason still holds; every notice about a case carries its link as a secret; a case's sequence widens
 * from an email on its first day; and what the member is asked to do follows why the payment failed.
 */
final class RecoveryNoticesTest extends TestCase
{
    public function test_only_the_payment_problem_and_the_final_notice_go_by_text_and_none_is_switched_off(): void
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

        $this->assertSame([TextNotice::PaymentProblem->value, TextNotice::FinalNotice->value], $texted);
    }

    public function test_the_boot_check_passes_the_part_s_notices_and_still_refuses_a_text_for_any_other_key(): void
    {
        $catalogue = new NotificationCatalogue;
        foreach (RecoveryNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }
        $household = new NotificationCatalogue;
        $household->declare(new NotificationEntry(
            key: RecoveryNotices::FINAL_NOTICE_HOUSEHOLD,
            hook: null,
            receivers: null,
            audience: Audience::Person,
            group: NotificationGroup::BillingAndAccount,
            channels: [Channel::Email, Channel::Text],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long('About {name}', 'Hello {name}.'), Wording::short('Hello {name}.')],
            samples: ['name' => 'Sample Person'],
        ));

        $this->assertSame([], TextNoticeGuard::problems($catalogue));
        $this->assertSame(['The notification recovery.finalNoticeHousehold names the text channel, which only the notices D94 names may use.'], TextNoticeGuard::problems($household));
    }

    public function test_a_notice_about_a_case_carries_its_link_as_a_secret(): void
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
        $this->assertSame(RecoveryNotices::ITEM, RecoveryNotices::sequenceOf(InvoiceLineType::ItemTerm));
        $this->assertSame(RecoveryNotices::DONATION, RecoveryNotices::sequenceOf(InvoiceLineType::Donation));
        $this->assertTrue(RecoveryNotices::carriesLink(RecoveryNotices::DUES));
        $this->assertFalse(RecoveryNotices::carriesLink(RecoveryNotices::COME_BACK_SEQUENCE));
    }

    public function test_what_the_member_is_asked_follows_the_latest_failure(): void
    {
        $later = RecoveryNotices::whatToDo(RecoveryCause::TryAgainLater, null);

        $this->assertSame($later, RecoveryNotices::whatToDo(RecoveryCause::ProviderFault, null), 'A company fault is retried as try again later is.');
        $this->assertNotSame($later, RecoveryNotices::whatToDo(RecoveryCause::TryAgainLater, PaymentFailureReason::NeverWorks), 'A retry that found the method never works asks for another.');
        $this->assertNotSame(RecoveryNotices::whatToDo(RecoveryCause::NeverWorks, null), RecoveryNotices::whatToDo(RecoveryCause::PayerMustAct, null), 'The payer must act has words of its own.');
        $this->assertNotSame($later, RecoveryNotices::whatToDo(RecoveryCause::NoSavedMethod, null));
    }
}
