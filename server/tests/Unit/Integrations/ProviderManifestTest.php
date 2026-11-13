<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Enums\Catalogue\HookName;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\MessageTransportAbility;
use App\Enums\Integrations\ProviderSettingType;
use App\Enums\Integrations\WebhookReceiverAbility;
use App\Support\Integrations\ManifestRefused;
use App\Support\Integrations\ProviderManifest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Integrations\TestProviderFolders;

/**
 * A provider's manifest (docs/design.md INT-2, INT-4, INT-6): read whole when it is well formed, refused
 * with what is wrong when it is not.
 */
final class ProviderManifestTest extends TestCase
{
    public function test_a_well_formed_manifest_is_read_whole(): void
    {
        $manifest = ProviderManifest::read((string) json_encode([...TestProviderFolders::scriptedManifest('Mail'), 'abilities' => ['carriesEmail', 'asksBack']]), 'Mail');

        $this->assertSame(['Mail', Capability::MessageTransport, '1', '1'], [$manifest->name, $manifest->capability, $manifest->contractVersion, $manifest->webhookContractVersion]);
        $this->assertSame([MessageTransportAbility::CarriesEmail, WebhookReceiverAbility::AsksBack], $manifest->abilities);
        $this->assertTrue($manifest->declares(WebhookReceiverAbility::AsksBack));
        $this->assertSame(ProviderSettingType::Address, $manifest->setting('endpoint')?->type);
        $this->assertTrue($manifest->setting('signingSecret')?->secret);
        $this->assertNull($manifest->setting('nothing'));
        $this->assertSame([HookName::PersonUpdated], $manifest->listensTo);
    }

    /**
     * Manifests that are refused, with what is wrong.
     *
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function refused(): array
    {
        return [
            'another name' => [['name' => 'Other'], 'names another provider'],
            'no version' => [['version' => ''], 'has no version'],
            'no capability there is' => [['capability' => 'teleporter'], 'capability there is not'],
            'an ability of no contract' => [['abilities' => ['flies']], 'ability its contracts do not name'],
            'asking back without a webhook' => [['abilities' => ['asksBack'], 'webhook' => null], 'ability its contracts do not name'],
            'a setting of no type' => [['settings' => [['key' => 'x', 'type' => 'colour']]], 'of a type there is not'],
            'a setting given twice' => [['settings' => [['key' => 'x', 'type' => 'text'], ['key' => 'x', 'type' => 'text']]], 'given twice'],
            'a hook there is not' => [['listensTo' => ['person.teleported']], 'hook there is not'],
            'a webhook that is not an object' => [['webhook' => 'yes'], 'other than an object'],
        ];
    }

    /**
     * @param  array<string, mixed>  $changes  What differs from a well-formed manifest.
     * @param  string  $why  What the refusal says.
     */
    #[DataProvider('refused')]
    public function test_a_manifest_that_is_not_well_formed_is_refused_with_what_is_wrong(array $changes, string $why): void
    {
        $manifest = array_filter([...TestProviderFolders::scriptedManifest('Mail'), ...$changes], static fn (mixed $value): bool => $value !== null);

        $this->expectException(ManifestRefused::class);
        $this->expectExceptionMessage($why);

        ProviderManifest::read((string) json_encode($manifest), 'Mail');
    }

    public function test_text_that_is_not_json_is_refused(): void
    {
        $this->expectException(ManifestRefused::class);

        ProviderManifest::read('{', 'Mail');
    }
}
