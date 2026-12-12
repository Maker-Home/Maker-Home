<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin;

use App\ApiClient\Capability;
use App\ApiClient\PluginFaultType;
use App\ApiClient\PluginState;
use App\Enums\Tone;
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
        $this->assertSame(['On', 'Off'], array_map(IntegrationWords::pluginState(...), PluginState::cases()));
        $this->assertSame([Tone::Success, Tone::Neutral], array_map(IntegrationWords::pluginStateTone(...), PluginState::cases()));
        $this->assertSame(['The plugin is now on.', 'The plugin is now off.'], array_map(IntegrationWords::pluginStateDone(...), PluginState::cases()));
        $this->assertSame('It stops at once: nothing is sent to it and it takes no calls. Its settings and records are kept.', IntegrationWords::pluginStateMeaning(PluginState::Off));
    }

    public function test_a_type_status_or_problem_this_client_does_not_know_reads_as_words_and_never_as_its_code(): void
    {
        $this->assertSame('Door bell', IntegrationWords::capability('doorBellInterface'));
        $this->assertSame('Paused for repair', IntegrationWords::pluginState('pausedForRepair'));
        $this->assertSame('Ran out of memory', IntegrationWords::faultType('ranOutOfMemory'));
        $this->assertSame('CAPTCHA', IntegrationWords::capability(Capability::ChallengeInterface));
        $this->assertSame('Timed out', IntegrationWords::faultType(PluginFaultType::TimedOut));
    }

    public function test_what_a_plugin_can_do_is_read_by_its_type_and_a_developers_ability_is_not_shown(): void
    {
        $this->assertSame('Lists the backups it keeps', IntegrationWords::ability(Capability::BackupDestinationInterface, 'lists'));
        $this->assertSame('Lists the files it keeps', IntegrationWords::ability(Capability::StorageInterface, 'lists'));
        $this->assertSame('Sends text messages', IntegrationWords::ability(Capability::MessageTransportInterface, 'carriesText'));
        $this->assertNull(IntegrationWords::ability(Capability::PaymentInterface, 'verifiesWithSender'));
        $this->assertNull(IntegrationWords::ability(Capability::MessageTransportInterface, 'respondsWithBody'));
        $this->assertSame('Prints receipts', IntegrationWords::ability(Capability::PaymentInterface, 'printsReceipts'));
    }

    public function test_a_plugin_with_no_capability_and_its_check_on_access_read_as_the_check_it_adds(): void
    {
        $this->assertSame('Adds a check to access', IntegrationWords::capability(null));
        $this->assertSame('Adds a check to access', IntegrationWords::ability(null, 'addsAccessRule'));
        $this->assertSame('Adds a check to access', IntegrationWords::ability(Capability::ChallengeInterface, 'addsAccessRule'));
    }

    public function test_no_capability_known_or_not_is_shown_with_the_word_interface(): void
    {
        foreach ([...Capability::cases(), 'calendarInterface', 'doorBellInterface'] as $capability) {
            $this->assertStringNotContainsString('nterface', IntegrationWords::capability($capability), 'A screen names what a plugin does, never its interface (D204).');
        }
        $this->assertSame('Messages', IntegrationWords::capability(Capability::MessageTransportInterface));
        $this->assertSame('Calendar', IntegrationWords::capability('calendarInterface'));
        $this->assertSame('Door bell', IntegrationWords::capability('doorBellInterface'));
    }

    public function test_a_faults_action_reads_as_what_the_plugin_does_and_then_the_call(): void
    {
        $this->assertSame('Messages, send', IntegrationWords::action('messageTransportInterface.send'));
        $this->assertSame('Payments, self test', IntegrationWords::action('paymentInterface.selfTest'));
        $this->assertSame('Payments, create checkout', IntegrationWords::action('paymentInterface.createCheckout'));
        $this->assertSame('Calendar, publish listing', IntegrationWords::action('calendarInterface.publishListing'));
        $this->assertSame('Webhook receiver, handle', IntegrationWords::action('webhookReceiver.handle'));
        $this->assertSame('Send', IntegrationWords::action('send'));
        $this->assertSame('Not recorded', IntegrationWords::action(''));
        foreach (Capability::cases() as $capability) {
            $this->assertStringNotContainsString('nterface', IntegrationWords::action($capability->value.'.selfTest'));
        }
    }
}
