<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin;

use App\ApiClient\Capability;
use App\ApiClient\PluginFaultKind;
use App\ApiClient\PluginState;
use App\Support\Admin\IntegrationWords;
use PHPUnit\Framework\TestCase;

/**
 * The plugins' words: every value the API sends is read in plain words, a value this client does not
 * know included, and no code value reaches a page.
 */
final class IntegrationWordsTest extends TestCase
{
    public function test_each_status_has_its_word_its_meaning_and_its_sentence_once_changed(): void
    {
        $this->assertSame(['On', 'Winding down', 'Past records only', 'Off'], array_map(IntegrationWords::pluginState(...), PluginState::cases()));
        $this->assertSame('The plugin now keeps past records only.', IntegrationWords::pluginStateDone(PluginState::HistoryOnly));
        $this->assertSame('The plugin is now on.', IntegrationWords::pluginStateDone(PluginState::InUse));
        $this->assertSame('Takes nothing new. Goes on with what it already has.', IntegrationWords::pluginStateMeaning(PluginState::Closing));
    }

    public function test_a_kind_status_or_problem_this_client_does_not_know_reads_as_words_and_never_as_its_code(): void
    {
        $this->assertSame('Door bell', IntegrationWords::capability('doorBellInterface'));
        $this->assertSame('Paused for repair', IntegrationWords::pluginState('pausedForRepair'));
        $this->assertSame('Ran out of memory', IntegrationWords::faultKind('ranOutOfMemory'));
        $this->assertSame('Robot checks', IntegrationWords::capability(Capability::ChallengeInterface));
        $this->assertSame('Too slow or no answer', IntegrationWords::faultKind(PluginFaultKind::TimedOut));
    }

    public function test_what_a_plugin_can_do_is_read_by_its_kind_and_a_developers_ability_is_not_shown(): void
    {
        $this->assertSame('Lists the backups it keeps', IntegrationWords::ability(Capability::BackupDestinationInterface, 'lists'));
        $this->assertSame('Lists the files it keeps', IntegrationWords::ability(Capability::StorageInterface, 'lists'));
        $this->assertSame('Sends text messages', IntegrationWords::ability(Capability::MessageTransportInterface, 'carriesText'));
        $this->assertNull(IntegrationWords::ability(Capability::PaymentInterface, 'asksBack'));
        $this->assertNull(IntegrationWords::ability(Capability::MessageTransportInterface, 'answersWithText'));
        $this->assertSame('Prints receipts', IntegrationWords::ability(Capability::PaymentInterface, 'printsReceipts'));
    }

    public function test_a_problems_summary_is_split_into_what_it_was_doing_and_its_technical_detail(): void
    {
        $this->assertSame(['doing' => 'Charge saved method', 'detail' => 'It stopped with an error.'], IntegrationWords::faultParts('paymentInterface.chargeSavedMethod: It stopped with an error.'));
        $this->assertSame(['doing' => null, 'detail' => 'The outside system did not answer.'], IntegrationWords::faultParts('The outside system did not answer.'));
    }
}
