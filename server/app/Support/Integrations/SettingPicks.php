<?php

declare(strict_types=1);

namespace App\Support\Integrations;

use App\Contracts\Capabilities\SettingChoice;
use App\Enums\Integrations\PluginSettingType;

/**
 * The shape of a value sent for a setting of type `choice` or `choiceMap` (docs/design.md INT-17), checked
 * against the manifest and made into what is kept. A pick is `{id, name}`. A map is an object by the core's
 * entry keys, each an object of the fields the manifest declares, each a pick, yes or no, or null for none.
 * An entry with no field set is left out.
 */
final class SettingPicks
{
    /**
     * The value as it is kept, or what is wrong with it.
     *
     * @param  ManifestSetting  $setting  The setting, of type choice or choice map.
     * @param  array<array-key, mixed>  $value  The value sent.
     * @param  list<string>  $entryKeys  For a map, the keys of the core's list it is keyed by now.
     * @return array<array-key, mixed>|string The value to keep, or the problem in words.
     */
    public static function kept(ManifestSetting $setting, array $value, array $entryKeys): array|string
    {
        if ($setting->type === PluginSettingType::Choice) {
            $choice = SettingChoice::fromKept($value);

            return $choice === null || count($value) !== 2 ? 'A pick is an object of an id and a name, each text of at most '.SettingChoice::MAX_LENGTH.' characters.' : $choice->kept();
        }
        $kept = [];
        foreach ($value as $entry => $fields) {
            if (! in_array((string) $entry, $entryKeys, true)) {
                return "There is no entry {$entry} to pick for.";
            }
            if (! is_array($fields)) {
                return "The entry {$entry} is an object of its fields.";
            }
            foreach ($fields as $key => $picked) {
                $field = $setting->field((string) $key);
                if ($field === null) {
                    return "An entry has no field {$key}.";
                }
                if ($picked === null) {
                    continue;
                }
                if ($field->type === PluginSettingType::Boolean) {
                    if (! is_bool($picked)) {
                        return "The field {$key} is true or false.";
                    }
                    $kept[(string) $entry][(string) $key] = $picked;

                    continue;
                }
                $choice = SettingChoice::fromKept($picked);
                if ($choice === null) {
                    return "The field {$key} is a pick: an object of an id and a name.";
                }
                $kept[(string) $entry][(string) $key] = $choice->kept();
            }
        }
        ksort($kept);

        return $kept;
    }
}
