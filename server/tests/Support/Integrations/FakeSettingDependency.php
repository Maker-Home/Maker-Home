<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Enums\Integrations\MessageTransportAbility;
use App\Enums\SettingType;
use App\Services\Integrations\ProviderDependents;
use App\Support\Integrations\InstalledProvider;
use App\Support\SettingDeclaration;
use App\Support\SettingDeclarations;

/**
 * A part's setting that names the provider some work goes by, declared through
 * {@see ProviderDependents::namedBySetting()} the way the notifications part declares the transport
 * email goes by: a text setting of a name of its own, empty by default, served by any message transport
 * that carries text messages, which the tiny provider of the support folder does not.
 */
final readonly class FakeSettingDependency
{
    /** The setting's name. */
    public string $setting;

    /**
     * Declare the setting and the dependency.
     *
     * @param  SettingDeclarations  $declarations  Where the setting is declared.
     * @param  ProviderDependents  $dependents  Where the dependency is declared.
     */
    public function __construct(SettingDeclarations $declarations, ProviderDependents $dependents)
    {
        $this->setting = 'fakeTextTransport'.bin2hex(random_bytes(4));
        $declarations->declare(new SettingDeclaration($this->setting, SettingType::Text, ''));
        $dependents->namedBySetting(
            $this->setting,
            static fn (InstalledProvider $provider): bool => $provider->can(MessageTransportAbility::CarriesText),
            'that text messages are sent by',
        );
    }
}
