<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ProviderWork;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;

/**
 * What still depends on a provider (docs/design.md INT-15, INT-13): a provider is switched off only when
 * nothing does. Each part that keeps something a provider serves (calls waiting on the webhook queue,
 * stored payment methods, messages still being delivered) adds a check in its own service provider, and a
 * check names what still depends, or answers null.
 *
 * A part whose setting chooses the provider some work goes by declares it with {@see namedBySetting()},
 * and the check is this class's, the same for every such setting: the provider is not switched off while
 * the setting names it, nor, while the setting is empty and so leaves the choice to the registry, while
 * it is the one provider in use that does that work. The refusal names the setting to change.
 */
final class ProviderDependents
{
    /** @var list<\Closure(InstalledProvider): ?string> The checks. */
    private array $checks = [];

    /**
     * Both are found when a check runs, not when the parts boot and add their checks, so a check reads
     * the settings and the providers the process has then.
     *
     * @param  \Closure(): SettingsReader  $settings  What each declared setting names.
     * @param  \Closure(): ProviderRegistry  $registry  The other providers in use, for a setting left empty.
     */
    public function __construct(
        private readonly \Closure $settings,
        private readonly \Closure $registry,
    ) {}

    /**
     * Add a check.
     *
     * @param  \Closure(InstalledProvider): ?string  $check  What still depends on the provider, in words for
     *                                                       an admin; null when nothing of its part does.
     */
    public function add(\Closure $check): void
    {
        $this->checks[] = $check;
    }

    /**
     * Declare a text setting that holds the id of the provider some work goes by, empty for the one the
     * registry finds: while it names a provider, or is empty and the provider is the only one in use that
     * does the work, that provider is not switched off.
     *
     * @param  string  $setting  The setting's name.
     * @param  \Closure(InstalledProvider): bool  $serves  Whether a provider can do the work.
     * @param  string  $work  The work, in words for an admin that follow "the provider": "that email, sign-in
     *                        links and notices among it, is sent by".
     */
    public function namedBySetting(string $setting, \Closure $serves, string $work): void
    {
        $this->checks[] = function (InstalledProvider $provider) use ($setting, $serves, $work): ?string {
            $named = ($this->settings)()->text($setting);
            if ($named === $provider->id->value) {
                return "The setting {$setting} names it as the provider {$work}; name another there first.";
            }
            if ($named !== '' || ! $serves($provider) || ! ProviderWork::New->allowedIn($provider->state) || $provider->unfit !== null) {
                return null;
            }
            foreach (($this->registry)()->ofCapability($provider->manifest->capability) as $other) {
                if ($other->id->value !== $provider->id->value && $serves($other)) {
                    return null;
                }
            }

            return "It is the only provider in use {$work}, and the setting {$setting} is empty, so it goes by this one; turn another on or name one in {$setting} first.";
        };
    }

    /**
     * Whether nothing still depends on a provider.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @return true|Refusal A refusal with code `stillDependedOn` that names what does.
     */
    public function nothingDependsOn(InstalledProvider $provider): true|Refusal
    {
        $reasons = [];
        foreach ($this->checks as $check) {
            $reason = $check($provider);
            if ($reason !== null) {
                $reasons[] = $reason;
            }
        }
        if ($reasons === []) {
            return true;
        }

        return new Refusal(
            RefusalCode::StillDependedOn,
            "The {$provider->name()} provider cannot be switched off yet: ".implode(' ', $reasons),
            'Something still depends on the provider; wind it down through closing or history only first.',
        );
    }
}
