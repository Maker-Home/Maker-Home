<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginState;
use App\Enums\SettingType;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;

/**
 * What still depends on a plugin (docs/design.md INT-15, INT-13, R213): a plugin is switched off only
 * when nothing still depends on it. Each part says what depends on a plugin, and every check is asked
 * when a plugin is switched off, and only then: a setting or a record that sends it work, something
 * under way or not settled, and something it keeps that would be lost. A part declares a check with
 * {@see add()}, or, for a text setting that holds a plugin's id, with {@see namedBySetting()}, whose check
 * is this class's.
 *
 * A plugin that does not fit is handed to nothing, so nothing depends on it: no check is asked, and an
 * admin always has a way out of a broken plugin, its waiting calls included, which nothing would work.
 * Each check names what still depends, in words for an admin, or answers null.
 */
final class PluginDependents
{
    /** @var list<\Closure(InstalledPlugin): ?string> What depends on it, asked when it is switched off. */
    private array $dependents = [];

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
     * Add a check of what depends on a plugin, asked when it is switched off.
     *
     * @param  \Closure(InstalledPlugin): ?string  $check  What still depends on it and what to change
     *                                                     first, in words for an admin; null when nothing
     *                                                     of its part does.
     */
    public function add(\Closure $check): void
    {
        $this->dependents[] = $check;
    }

    /**
     * Declare a text setting that holds the id of the plugin some work goes by, empty for the one the
     * registry finds: while it names a plugin, or is empty and the plugin is the only one that is on and
     * does the work, that plugin is not switched off.
     *
     * @param  string  $setting  The setting's name.
     * @param  \Closure(InstalledPlugin): bool  $serves  Whether a plugin can do the work.
     * @param  string  $work  The work, in words for an admin that follow "the plugin": "that email, sign-in
     *                        links and notices among it, is sent by".
     */
    public function namedBySetting(string $setting, \Closure $serves, string $work): void
    {
        $this->dependents[] = function (InstalledPlugin $plugin) use ($setting, $serves, $work): ?string {
            $named = ($this->settings)()->storedText($setting);
            if ($named === $plugin->id->value) {
                return "The setting {$setting} names it as the plugin {$work}; name another there first.";
            }
            $capability = $plugin->manifest->capability;
            if ($named !== '' || $capability === null || ! $serves($plugin) || $plugin->state !== PluginState::InUse) {
                return null;
            }
            foreach (($this->registry)()->ofCapability($capability) as $other) {
                if ($other->id->value !== $plugin->id->value && $serves($other)) {
                    return null;
                }
            }

            return "It is the only plugin that is on {$work}, and the setting {$setting} is empty, so it goes by this one; turn another on or name one in {$setting} first.";
        };
    }

    /**
     * Declare a setting that sends work to the plugins it names, with the check its part makes of a value
     * as it is saved (INT-13, INT-15): a value that names a plugin that cannot take the work is refused
     * there, and a value already stored that does is listed by {@see strandedSettings()}. The setting may be
     * of any type: a text setting that holds one plugin's id, or a structured one that names several, and
     * its value is read by the type it is declared with. A save of it takes the lock every change of a
     * plugin's state holds before its check, and each check of what depends on a plugin reads the setting
     * as stored, not as the process first read it, so naming a plugin and switching it off at one moment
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
     * Whether nothing still depends on a plugin that is to be switched off. A plugin that does not fit
     * is asked nothing.
     *
     * @param  InstalledPlugin  $plugin  The plugin, as it is now.
     * @return true|Refusal A refusal with code `stillDependedOn` that names what does.
     */
    public function nothingDependsOn(InstalledPlugin $plugin): true|Refusal
    {
        if ($plugin->unfit !== null) {
            return true;
        }
        $reasons = [];
        foreach ($this->dependents as $check) {
            $reason = $check($plugin);
            if ($reason !== null) {
                $reasons[] = $reason;
            }
        }
        if ($reasons === []) {
            return true;
        }

        return new Refusal(
            RefusalCode::StillDependedOn,
            "The {$plugin->name()} plugin cannot be disabled yet: ".implode(' ', $reasons),
            'Something still depends on the plugin; the message names what, and what to change first.',
        );
    }
}
