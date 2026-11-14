<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\CallProof;
use App\Contracts\Capabilities\MessageRecipient;
use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Capabilities\PluginSettings;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Enums\IncomingWebhooks\IncomingWebhookState;
use App\Enums\Integrations\CallProofVerdict;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\ListedCapability;
use App\Enums\Integrations\PluginSettingType;
use PHPUnit\Framework\TestCase;

/**
 * The contracts' value objects refuse an answer that breaks their rules, as nonsense the guard records
 * (docs/design.md INT-11), and the enums of the part say what they mean.
 */
final class ContractValuesTest extends TestCase
{
    public function test_a_proof_names_its_record_unless_it_is_refused_with_a_reason(): void
    {
        $this->assertSame('r', CallProof::proven('r')->recordKey);
        $this->assertSame('why', CallProof::refused('why')->reason);
        foreach ([static fn (): CallProof => CallProof::proven(''), static fn (): CallProof => CallProof::proven(str_repeat('k', CallProof::RECORD_KEY_MAX_LENGTH + 1)), static fn (): CallProof => CallProof::refused(' ')] as $make) {
            try {
                $make();
                $this->fail('A proof that breaks its rules is nonsense.');
            } catch (PluginNonsense) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_an_unproven_call_whose_record_key_is_empty_or_too_long_is_refused_not_nonsense(): void
    {
        foreach (['', ' ', str_repeat('k', CallProof::RECORD_KEY_MAX_LENGTH + 1)] as $key) {
            $proof = CallProof::askBack($key);

            $this->assertSame([CallProofVerdict::Refused, null], [$proof->verdict, $proof->recordKey]);
            $this->assertNotSame('', trim((string) $proof->reason));
        }
        $this->assertSame([CallProofVerdict::AskBack, 'r'], [CallProof::askBack('r')->verdict, CallProof::askBack('r')->recordKey]);
    }

    public function test_a_recipient_is_one_person_or_one_place_and_a_test_says_what_it_found(): void
    {
        $this->assertFalse(MessageRecipient::person('a@example.org')->isPlace());
        $this->assertTrue(MessageRecipient::place('announcements')->isPlace());
        $this->expectException(PluginNonsense::class);

        new SelfTestOutcome(true, '');
    }

    public function test_settings_answer_each_value_by_its_type_and_a_dump_shows_no_value(): void
    {
        $settings = new PluginSettings(['key' => 'secret-value', 'count' => 3, 'rate' => 1.5, 'on' => true]);

        $this->assertSame(['secret-value', null, 3, 1.5, true, null], [$settings->text('key'), $settings->text('count'), $settings->integer('count'), $settings->number('rate'), $settings->boolean('on'), $settings->boolean('missing')]);
        $this->assertStringNotContainsString('secret-value', print_r($settings, true));
    }

    public function test_a_setting_type_accepts_only_its_own_values(): void
    {
        $this->assertTrue(PluginSettingType::Number->accepts(2));
        $this->assertTrue(PluginSettingType::Number->accepts(2.5));
        $this->assertFalse(PluginSettingType::Integer->accepts(2.5));
        $this->assertFalse(PluginSettingType::Boolean->accepts('true'));
        $this->assertTrue(PluginSettingType::Address->accepts('https://example.com'));
    }

    public function test_every_state_of_a_call_is_a_state_of_the_contract_and_every_listed_capability_is_a_capability(): void
    {
        $this->assertSame(['waiting', 'processed', 'failed', 'refused'], array_map(static fn (IncomingWebhookState $state): string => $state->value, IncomingWebhookState::cases()));
        foreach (ListedCapability::cases() as $listed) {
            $this->assertSame($listed->value, $listed->capability()->value);
        }
        $this->assertSame(ListedCapability::BackupDestinationInterface, Capability::BackupDestinationInterface->listed());
        $this->assertSame('1', Capability::BackupDestinationInterface->contractVersion());
        $this->assertNull(Capability::EventPublisherInterface->contract());
    }
}
