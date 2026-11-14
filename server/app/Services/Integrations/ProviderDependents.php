<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ProviderState;
use App\Enums\Integrations\ProviderWork;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;

/**
 * What still depends on a provider (docs/design.md INT-15, INT-13, R213): a provider is wound down or
 * switched off only when nothing would be left without it. There are two kinds of dependent, and each
 * change of state asks only the kind it would strand.
 *
 * - Work a setting sends to the provider (the transport email goes by, the transport alerts are posted
 *   at, the places a queue posts to, the destination backups go to) is new work, which only a provider
 *   in use takes on. So it is asked of every change to a state that takes on no new work: closing,
 *   history only and off alike. A part declares one with {@see addChosenWork()}, or, for a text setting
 *   that holds a provider's id, with {@see namedBySetting()}, whose check is this class's.
 * - What the provider still serves (calls waiting on the webhook queue, people's chat accounts tied to
 *   it, an import run under way) goes on while it winds down, and is asked only when it is switched
 *   off. A part declares one with {@see add()}.
 *
 * A change to in use strands nothing and asks neither. A provider that does not fit is handed to nothing
 * in any state, so nothing depends on it: neither kind is asked, and an admin always has a way out of a
 * broken provider, its waiting calls included, which nothing would work. The exception is a provider
 * that does not fit only because an update waits: closing or history only accepts its folder, so it
 * fits once changed and is asked as any other. Each check names what still depends, in words for an
 * admin, or answers null.
 */
final class ProviderDependents
{
    /** @var list<\Closure(InstalledProvider): ?string> What it still serves, asked when it is switched off. */
    private array $served = [];

    /** @var list<\Closure(InstalledProvider): ?string> The work a setting sends to it, asked whenever it is to take on no new work. */
    private array $chosen = [];

    /** @var array<string, \Closure(string): ?string> The settings that send work to the provider they name, each with what is wrong with a value. */
    private array $choosing = [];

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
     * Add a check of what a provider still serves, asked when it is switched off.
     *
     * @param  \Closure(InstalledProvider): ?string  $check  What it still serves, in words for an admin;
     *                                                       null when nothing of its part is.
     */
    public function add(\Closure $check): void
    {
        $this->served[] = $check;
    }

    /**
     * Add a check of the work a setting, or what a person set on a record, sends to a provider, asked of
     * every change to a state that takes on no new work.
     *
     * @param  \Closure(InstalledProvider): ?string  $check  The work that would stop and what to change
     *                                                       first, in words for an admin; null when none
     *                                                       of its part's work goes by it.
     */
    public function addChosenWork(\Closure $check): void
    {
        $this->chosen[] = $check;
    }

    /**
     * Declare a text setting that holds the id of the provider some work goes by, empty for the one the
     * registry finds: while it names a provider, or is empty and the provider is the only one in use that
     * does the work, that provider is neither wound down nor switched off.
     *
     * @param  string  $setting  The setting's name.
     * @param  \Closure(InstalledProvider): bool  $serves  Whether a provider can do the work.
     * @param  string  $work  The work, in words for an admin that follow "the provider": "that email, sign-in
     *                        links and notices among it, is sent by".
     */
    public function namedBySetting(string $setting, \Closure $serves, string $work): void
    {
        $this->chosen[] = function (InstalledProvider $provider) use ($setting, $serves, $work): ?string {
            $named = ($this->settings)()->text($setting);
            if ($named === $provider->id->value) {
                return "The setting {$setting} names it as the provider {$work}; name another there first.";
            }
            if ($named !== '' || ! $serves($provider) || ! ProviderWork::New->allowedIn($provider->state)) {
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
     * Declare a text setting that sends work to the provider it names, with the check its part makes of
     * a value as it is saved (INT-13, INT-15): a value that names a provider that takes on no new work is
     * refused there, and a value already stored that does is listed by {@see strandedSettings()}.
     *
     * @param  string  $setting  The setting's name.
     * @param  \Closure(string): ?string  $problem  What is wrong with a value, in words for an admin; null
     *                                              when the work it names a provider for still goes.
     */
    public function choosingSetting(string $setting, \Closure $problem): void
    {
        $this->choosing[$setting] = $problem;
    }

    /**
     * Each declared setting whose stored value sends its work to a provider that cannot take it now,
     * with why, so the work stops with nothing else saying so (`mh providers waiting`, R220).
     *
     * @return array<string, string> Why, by the setting's name, in name order.
     */
    public function strandedSettings(): array
    {
        $stranded = [];
        foreach ($this->choosing as $setting => $problem) {
            $why = $problem(($this->settings)()->text($setting));
            if ($why !== null) {
                $stranded[$setting] = $why;
            }
        }
        ksort($stranded, SORT_STRING);

        return $stranded;
    }

    /**
     * Whether nothing still depends on a provider that is to be given a state.
     *
     * @param  InstalledProvider  $provider  The provider, as it is now.
     * @param  ProviderState  $state  The state it is to be given.
     * @return true|Refusal A refusal with code `stillDependedOn` that names what does.
     */
    public function nothingDependsOn(InstalledProvider $provider, ProviderState $state): true|Refusal
    {
        if ($state->takesOnNew() || $state === $provider->state || ! self::fitsAfter($provider, $state)) {
            return true;
        }
        $checks = $state === ProviderState::Off ? [...$this->chosen, ...$this->served] : $this->chosen;
        $reasons = [];
        foreach ($checks as $check) {
            $reason = $check($provider);
            if ($reason !== null) {
                $reasons[] = $reason;
            }
        }
        if ($reasons === []) {
            return true;
        }

        return $state === ProviderState::Off
            ? new Refusal(
                RefusalCode::StillDependedOn,
                "The {$provider->name()} provider cannot be switched off yet: ".implode(' ', $reasons),
                'Something still depends on the provider; the message names what, and what to change first.',
            )
            : new Refusal(
                RefusalCode::StillDependedOn,
                "The {$provider->name()} provider cannot be wound down yet, because it would take on no new work: ".implode(' ', $reasons),
                'Work a setting sends to the provider would stop; the message names the setting to change first.',
            );
    }

    /**
     * Whether a provider fits once it has the state: it fits now, or the one reason it does not is an
     * update waiting, which giving it a state it is handed in accepts (SEC-25), so the change itself
     * makes it fit and hands it work again.
     *
     * @param  InstalledProvider  $provider  The provider, as it is now.
     * @param  ProviderState  $state  The state it is to be given.
     */
    private static function fitsAfter(InstalledProvider $provider, ProviderState $state): bool
    {
        return $provider->unfit === null || ($provider->updateWaiting && $state->isHanded());
    }
}
