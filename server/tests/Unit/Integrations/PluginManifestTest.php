<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\MessageTransportInterface;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\MessageTransportAbility;
use App\Enums\Integrations\PluginSettingType;
use App\Enums\Integrations\WebhookReceiverAbility;
use App\Support\Integrations\ManifestRefused;
use App\Support\Integrations\ManifestSetting;
use App\Support\Integrations\PluginManifest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Tests\Support\Integrations\TestPluginFolders;

/**
 * A plugin's manifest, read whole when well formed and refused with what is wrong when not (INT-2, INT-4,
 * INT-6, INT-9).
 */
final class PluginManifestTest extends TestCase
{
    public function test_a_well_formed_manifest_is_read_whole(): void
    {
        $manifest = PluginManifest::read((string) json_encode([
            ...TestPluginFolders::scriptedManifest('Mail'),
            'abilities' => ['carriesEmail', 'verifiesWithSender'],
            'webhook' => ['contractVersion' => '1', 'headers' => ['X-Event-Type', 'x-event-type', 'x-delivery-id']],
        ]), 'Mail');

        $this->assertSame(['Mail', Capability::MessageTransportInterface, MessageTransportInterface::VERSION, '1'], [$manifest->name, $manifest->capability, $manifest->contractVersion, $manifest->webhookContractVersion]);
        $this->assertSame([MessageTransportAbility::CarriesEmail, WebhookReceiverAbility::VerifiesWithSender], $manifest->abilities);
        $this->assertTrue($manifest->declares(WebhookReceiverAbility::VerifiesWithSender));
        $this->assertSame(PluginSettingType::Url, $manifest->setting('endpoint')?->type);
        $this->assertTrue($manifest->setting('signingSecret')?->secret);
        $this->assertFalse($manifest->setting('signingSecret')->needed, 'A setting is not needed unless its manifest marks it.');
        $this->assertNull($manifest->setting('nothing'));
        $this->assertSame([], $manifest->listensTo);
        $this->assertSame([ClockInterface::class], $manifest->services);
        $this->assertSame(['x-event-type', 'x-delivery-id'], $manifest->webhookHeaders);
    }

    /**
     * Manifests that are refused, with what is wrong.
     *
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function refused(): array
    {
        return [
            'another name' => [['name' => 'Other'], 'names another plugin'],
            'no version' => [['version' => ''], 'has no version'],
            'no capability there is' => [['capability' => 'teleporter'], 'capability there is not'],
            'an ability of no contract' => [['abilities' => ['flies']], 'ability its contracts do not name'],
            'asking back without a webhook' => [['abilities' => ['verifiesWithSender'], 'webhook' => null], 'ability its contracts do not name'],
            'a setting of no type' => [['settings' => [['key' => 'x', 'type' => 'colour']]], 'of a type there is not'],
            'a setting needed by a word' => [['settings' => [['key' => 'x', 'type' => 'text', 'needed' => 'yes']]], 'of a type there is not'],
            'a default on a secret' => [['settings' => [['key' => 'x', 'type' => 'text', 'secret' => true, 'default' => 'word']]], 'gives a default to a secret, x'],
            'a default on a choice' => [['settings' => [['key' => 'x', 'type' => 'choice', 'list' => 'channels', 'default' => 'one']]], 'gives a default to a pick, x'],
            'a default on a choice map' => [['settings' => [['key' => 'x', 'type' => 'choiceMap', 'entries' => 'taxes', 'fields' => [['key' => 'y', 'type' => 'boolean']], 'default' => true]]], 'gives a default to a pick, x'],
            'a default of another type' => [['settings' => [['key' => 'x', 'type' => 'integer', 'default' => '7']]], 'a default that is not of its type'],
            'a default that is not whole' => [['settings' => [['key' => 'x', 'type' => 'integer', 'default' => 7.5]]], 'a default that is not of its type'],
            'a setting given twice' => [['settings' => [['key' => 'x', 'type' => 'text'], ['key' => 'x', 'type' => 'text']]], 'given twice'],
            'a hook there is not' => [['listensTo' => ['person.teleported']], 'hook there is not'],
            'a hook nothing would hand it' => [['listensTo' => ['person.updated']], 'nothing yet hands a hook to a plugin'],
            'a webhook that is not an object' => [['webhook' => 'yes'], 'other than an object'],
            'a secret and no least authority' => [['leastAuthority' => null], 'does not state the least authority'],
            'a secret and an empty least authority' => [['leastAuthority' => ' '], 'does not state the least authority'],
            'services that are not a list' => [['services' => 'clock'], 'services as something other than a list'],
            'a kept header that carries a credential' => [['webhook' => ['contractVersion' => '1', 'headers' => ['Authorization']]], 'carries a credential'],
            'a kept header that carries a caller\'s key' => [['webhook' => ['contractVersion' => '1', 'headers' => ['MH-Caller-Key']]], 'carries a credential'],
            'a kept header that is no header' => [['webhook' => ['contractVersion' => '1', 'headers' => ['x event']]], 'not a header'],
        ];
    }

    /**
     * @param  array<string, mixed>  $changes  What differs from a well-formed manifest.
     * @param  string  $why  What the refusal says.
     */
    #[DataProvider('refused')]
    public function test_a_manifest_that_is_not_well_formed_is_refused_with_what_is_wrong(array $changes, string $why): void
    {
        $manifest = array_filter([...TestPluginFolders::scriptedManifest('Mail'), ...$changes], static fn (mixed $value): bool => $value !== null);

        $this->expectException(ManifestRefused::class);
        $this->expectExceptionMessage($why);

        PluginManifest::read((string) json_encode($manifest), 'Mail');
    }

    public function test_a_manifest_with_no_secret_need_state_no_least_authority(): void
    {
        $manifest = PluginManifest::read((string) json_encode([
            ...TestPluginFolders::scriptedManifest('Mail'),
            'settings' => [['key' => 'fromName', 'type' => 'text', 'secret' => false, 'description' => 'Who it is from.']],
            'leastAuthority' => null,
        ]), 'Mail');

        $this->assertNull($manifest->leastAuthority);
    }

    public function test_a_setting_marked_needed_is_read_as_needed(): void
    {
        $settings = TestPluginFolders::scriptedManifest('Mail')['settings'];
        $settings[1]['needed'] = true;

        $manifest = PluginManifest::read((string) json_encode([...TestPluginFolders::scriptedManifest('Mail'), 'settings' => $settings]), 'Mail');

        $this->assertSame(['fromName'], array_values(array_map(static fn (ManifestSetting $setting): string => $setting->key, array_filter($manifest->settings, static fn (ManifestSetting $setting): bool => $setting->needed))));
    }

    public function test_a_default_of_the_settings_type_is_read_and_listed_by_key(): void
    {
        $manifest = PluginManifest::read((string) json_encode([
            ...TestPluginFolders::scriptedManifest('Mail'),
            'settings' => [
                ['key' => 'keepDays', 'type' => 'integer', 'default' => 7],
                ['key' => 'ratio', 'type' => 'number', 'default' => 1.5],
                ['key' => 'sandbox', 'type' => 'boolean', 'default' => false],
                ['key' => 'fromName', 'type' => 'text'],
            ],
            'leastAuthority' => null,
        ]), 'Mail');

        $this->assertSame(7, $manifest->setting('keepDays')?->default);
        $this->assertNull($manifest->setting('fromName')?->default, 'A setting has no default unless its manifest gives one.');
        $this->assertSame(['keepDays' => 7, 'ratio' => 1.5, 'sandbox' => false], $manifest->defaults());
    }

    public function test_text_that_is_not_json_is_refused(): void
    {
        $this->expectException(ManifestRefused::class);

        PluginManifest::read('{', 'Mail');
    }
}
