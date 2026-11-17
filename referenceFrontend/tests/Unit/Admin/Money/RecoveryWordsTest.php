<?php

declare(strict_types=1);

namespace Tests\Unit\Admin\Money;

use App\ApiClient\Channel;
use App\ApiClient\MessageState;
use App\ApiClient\RecoveryCaseNextStep;
use App\ApiClient\RecoveryNextStepType;
use App\Support\Admin\RecoveryWords;
use PHPUnit\Framework\TestCase;

/**
 * The words of the payments board and a recovery case's page: the status filter and the standings it
 * asks for, the days overdue from the due day, the next step, and a message's notification, channel and
 * status.
 */
final class RecoveryWordsTest extends TestCase
{
    public function test_the_status_filter_offers_open_first_and_open_asks_for_every_open_standing(): void
    {
        $this->assertSame(['open' => 'Open', 'withAdmins' => 'With admins', 'waitingOnMember' => 'Waiting on member', 'retrying' => 'Retrying', 'recovered' => 'Recovered', 'ended' => 'Ended'], RecoveryWords::statusChoices());
        $this->assertSame('retrying,waitingOnMember,withAdmins', RecoveryWords::standingsFor(RecoveryWords::OPEN));
        $this->assertSame('recovered', RecoveryWords::standingsFor('recovered'));
    }

    public function test_days_overdue_count_whole_days_from_the_due_day_and_never_go_below_nothing(): void
    {
        $this->assertSame(12, RecoveryWords::daysOverdue('2030-01-08', '2030-01-20'));
        $this->assertSame(1, RecoveryWords::daysOverdue('2030-02-28', '2030-03-01'));
        $this->assertSame(0, RecoveryWords::daysOverdue('2030-01-20', '2030-01-20'));
        $this->assertSame(0, RecoveryWords::daysOverdue('2030-01-21', '2030-01-20'));
        $this->assertSame(0, RecoveryWords::daysOverdue('not a day', '2030-01-20'));
    }

    public function test_the_next_step_names_what_comes_and_its_day(): void
    {
        $this->assertSame('None', RecoveryWords::nextStep(null));
        $this->assertSame('Payment expected, 25 Jan 2030', RecoveryWords::nextStep(new RecoveryCaseNextStep(RecoveryNextStepType::ExpectedPayment, '2030-01-25')));
        $this->assertSame('Retry, 18 Jan 2030', RecoveryWords::nextStep(new RecoveryCaseNextStep(RecoveryNextStepType::Retry, '2030-01-18')));
        $this->assertSame('Next message, 19 Jan 2030', RecoveryWords::nextStep(new RecoveryCaseNextStep(RecoveryNextStepType::Message, '2030-01-19')));
        $this->assertSame('Contact the payer, 22 Jan 2030', RecoveryWords::nextStep(new RecoveryCaseNextStep(RecoveryNextStepType::Contact, '2030-01-22')));
        $this->assertSame('Call later, 22 Jan 2030', RecoveryWords::nextStep(new RecoveryCaseNextStep('callLater', '2030-01-22')));
    }

    public function test_a_message_is_named_in_words_and_never_by_its_keys(): void
    {
        $this->assertSame('Payment problem', RecoveryWords::notification('payment.problem'));
        $this->assertSame('—', RecoveryWords::notification(null));
        $this->assertSame('Text message', RecoveryWords::channel(Channel::Text));
        $this->assertSame('Direct message in chat', RecoveryWords::channel(Channel::ChatDirectMessage));
        $this->assertSame('Waiting to send', RecoveryWords::messageState(MessageState::Waiting));
        $this->assertSame('Marked as spam', RecoveryWords::messageState(MessageState::Complained));
        $this->assertSame('Not sent', RecoveryWords::messageState(MessageState::Failed));
    }
}
