<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginState;
use App\Enums\Integrations\PluginWork;
use App\Enums\SettingType;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;

/**
 * What still depends on a plugin (docs/design.md INT-15, INT-13, R213): a plugin is wound down or
 * switched off only when nothing would be left without it. There are two types of dependent, and each
 * change of state asks only the type it would strand.
 *
 * - Work a setting sends to the plugin (the transport email goes by, the transport alerts are posted
 *   at, the places a queue posts to, the destination backups go to) is new work, which only a plugin
 *   in use takes on. So it is asked of every change to a state that takes on no new work: closing,
 *   history only and off alike. A part declares one with {@see addChosenWork()}, or, for a text setting
 *   that holds a plugin's id, with {@see namedBySetting()}, whose check is this class's.
 * - What the plugin still serves (calls waiting on the webhook queue, people's chat accounts tied to
 *   it, an import run under way) goes on while it winds down, and is asked only when it is switched
 *   off. A part declares one with {@see add()}.
 *
 * A change to in use strands nothing and asks neither. A plugin that does not fit is handed to nothing
 * in any state, so nothing depends on it: neither type is asked, and an admin always has a way out of a
 * broken plugin, its waiting calls included, which nothing would work. Each check names what still
 * depends, in words for an admin, or answers null.
 */
final class PluginDependents
{
    /** @var list<\Closure(InstalledPlugin): ?string> What it still serves, asked when it is switched off. */
    private array $served = [];

    /** @var list<\Closure(InstalledPlugin): ?string> The work a setting sends to it, asked whenever it is to take on no new work. */
    private array $chosen = [];

    /** @var array<string, \Closure(string|int|bool|array<array-key, mixed>): ?string> The settings that send work to the plugins they name, each with what is wrong with a value. */
    private array $choosing = [];

    /**
     * Both are found when a check runs, not when the parts boot and add their checks, so a check reads
     * the settings and the plugins the process has then.
     *
     * @param  \Closure(): SettingsReader  $settings  What each declared setting names, as stored now.
     * @param  \Closure(): PluginRegistry  $registry  The other plugins in use, for a setting left empty.
     * @param  \Closure(): SettingChecks  $checks  Where a choosing setting's writers are given the lock of the plugins' states.
     * @param  \Closure(): SettingDeclarations  $declarations  The type each choosing setting is declared with, which its value is read by.
     */
    public function __construct(
        private readonly \Closure $settings,
        private readonly \Closure $registry,
        private readonly \Closure $checks,
        private readonly \Closure $declarations,
    ) {}

    /**
     * Add a check of what a plugin still serves, asked when it is switched off.
     *
     * @param  \Closure(InstalledPlugin): ?string  $check  What it still serves, in words for an admin;
     *                                                     null when nothing of its part is.
     */
    public function add(\Closure $check): void
    {
        $this->served[] = $check;
    }

    /**
     * Add a check of the work a setting, or what a person set on a record, sends to a plugin, asked of
     * every change to a state that takes on no new work.
     *
     * @param  \Closure(InstalledPlugin): ?string  $check  The work that would stop and what to change
     *                                                     first, in words for an admin; null when none
     *                                                     of its part's work goes by it.
     */
    public function addChosenWork(\Closure $check): void
    {
        $this->chosen[] = $check;
    }

    /**
     * Declare a text setting that holds the id of the plugin some work goes by, empty for the one the
     * registry finds: while it names a plugin, or is empty and the plugin is the only one in use that
     * does the work, that plugin is neither wound down nor switched off.
     *
     * @param  string  $setting  The setting's name.
     * @param  \Closure(InstalledPlugin): bool  $serves  Whether a plugin can do the work.
     * @param  string  $work  The work, in words for an admin that follow "the plugin": "that email, sign-in
     *                        links and notices among it, is sent by".
     */
    public function namedBySetting(string $setting, \Closure $serves, string $work): void
    {
        $this->chosen[] = function (InstalledPlugin $plugin) use ($setting, $serves, $work): ?string {
            $named = ($this->settings)()->storedText($setting);
            if ($named === $plugin->id->value) {
                return "The setting {$setting} names it as the plugin {$work}; name another there first.";
            }
            if ($named !== '' || ! $serves($plugin) || ! PluginWork::New->allowedIn($plugin->state)) {
                return null;
            }
            foreach (($this->registry)()->ofCapability($plugin->manifest->capability) as $other) {
                if ($other->id->value !== $plugin->id->value && $serves($other)) {
                    return null;
                }
            }

            return "It is the only plugin in use {$work}, and the setting {$setting} is empty, so it goes by this one; turn another on or name one in {$setting} first.";
        };
    }

    /**
     * Declare a setting that sends work to the plugins it names, with the check its part makes of a value
     * as it is saved (INT-13, INT-15): a value that names a plugin that cannot take the work is refused
     * there, and a value already stored that does is listed by {@see strandedSettings()}. The setting may be
     * of any type: a text setting that holds one plugin's id, or a structured one that names several, and
     * its value is read by the type it is declared with. A save of it takes the lock every change of a
     * plugin's state holds before its check, and each check of what depends on a plugin reads the setting
     * as stored, not as the process first read it, so naming a plugin and winding it down at one moment
     * cannot both pass.
     *
     * @param  string  $setting  The setting's name.
     * @param  \Closure(string|int|bool|array<array-key, mixed>): ?string  $problem  What is wrong with a value of the declared type, in words for an admin; null when the work it names a plugin for still goes.
     */
    public function choosingSetting(string $setting, \Closure $problem): void
    {
        $this->choosing[$setting] = $problem;
        ($this->checks)()->lockFirst($setting, PluginAdministration::STATE_LOCK);
    }

    /**
     * The check of a text setting that holds one plugin's id, as {@see choosingSetting()} takes a check of
     * any type: a value that is not text, which the setting's type never stores, names no plugin.
     *
     * @param  \Closure(string): ?string  $problem  What is wrong with a text value, in words for an admin.
     * @return \Closure(string|int|bool|array<array-key, mixed>): ?string
     */
    public static function ofText(\Closure $problem): \Closure
    {
        return static fn (string|int|bool|array $value): ?string => is_string($value) ? $problem($value) : 'This is a plugin\'s id, or empty.';
    }

    /**
     * Each declared setting whose stored value sends its work to a plugin that cannot take it now,
     * with why, so the work stops with nothing else saying so (`mh plugins waiting`, R220).
     *
     * @return array<string, string> Why, by the setting's name, in name order.
     *
     * @throws \LogicException For a choosing setting that is not declared.
     */
    public function strandedSettings(): array
    {
        $stranded = [];
        foreach ($this->choosing as $setting => $problem) {
            $why = $problem($this->valueOf($setting));
            if ($why !== null) {
                $stranded[$setting] = $why;
            }
        }
        ksort($stranded, SORT_STRING);

        return $stranded;
    }

    /**
     * A setting's value, read by the type it is declared with.
     *
     * @param  string  $setting  The setting's name.
     * @return string|int|bool|array<array-key, mixed>
     *
     * @throws \LogicException For a setting that is not declared.
     */
    private function valueOf(string $setting): string|int|bool|array
    {
        $declaration = ($this->declarations)()->find($setting) ?? throw new \LogicException("The setting {$setting} is not declared.");
        $settings = ($this->settings)();

        return match ($declaration->type) {
            SettingType::Text => $settings->text($setting),
            SettingType::Integer => $settings->integer($setting),
            SettingType::Boolean => $settings->boolean($setting),
            SettingType::Structured => $settings->structured($setting),
        };
    }

    /**
     * Whether nothing still depends on a plugin that is to be given a state.
     *
     * @param  InstalledPlugin  $plugin  The plugin, as it is now.
     * @param  PluginState  $state  The state it is to be given.
     * @return true|Refusal A refusal with code `stillDependedOn` that names what does.
     */
    public function nothingDependsOn(InstalledPlugin $plugin, PluginState $state): true|Refusal
    {
        if ($state->takesOnNew() || $state === $plugin->state || $plugin->unfit !== null) {
            return true;
        }
        $checks = $state === PluginState::Off ? [...$this->chosen, ...$this->served] : $this->chosen;
        $reasons = [];
        foreach ($checks as $check) {
            $reason = $check($plugin);
            if ($reason !== null) {
                $reasons[] = $reason;
            }
        }
        if ($reasons === []) {
            return true;
        }

        return $state === PluginState::Off
            ? new Refusal(
                RefusalCode::StillDependedOn,
                "The {$plugin->name()} plugin cannot be disabled yet: ".implode(' ', $reasons),
                'Something still depends on the plugin; the message names what, and what to change first.',
            )
            : new Refusal(
                RefusalCode::StillDependedOn,
                "The {$plugin->name()} plugin cannot be wound down yet, because it would take on no new work: ".implode(' ', $reasons),
                'Work a setting sends to the plugin would stop; the message names the setting to change first.',
            );
    }
}
