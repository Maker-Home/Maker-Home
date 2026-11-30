<?php

declare(strict_types=1);

namespace App\Support\Hardware;

use App\Enums\Catalogue\HardwareType;

/**
 * A piece of hardware's settings against its type's list (docs/design.md HW-17): the check of what is sent,
 * which replaces the whole, and the values as they are kept and answered, every name the type states
 * present, a name left out at the value it starts from.
 */
final readonly class HardwareSettingValues
{
    /**
     * Why what was sent is not taken, by the name of the setting each fault is about; empty where it is.
     * A name the type does not state is a fault, and a rule across settings is asked only once every value
     * passes its own.
     *
     * @param  HardwareType  $type  The piece's type.
     * @param  array<array-key, mixed>  $sent  The values sent, by name.
     * @return array<string, string>
     */
    public static function faults(HardwareType $type, array $sent): array
    {
        $faults = [];
        $declared = [];
        foreach ($type->settings() as $setting) {
            $declared[$setting->name] = true;
            if (array_key_exists($setting->name, $sent)) {
                $fault = $setting->fault($sent[$setting->name]);
                if ($fault !== null) {
                    $faults[$setting->name] = $fault;
                }
            }
        }
        foreach (array_keys($sent) as $name) {
            if (! isset($declared[$name])) {
                $faults[(string) $name] = 'This hardware takes no such setting.';
            }
        }

        return $faults === [] ? $type->settingFaults(self::kept($type, $sent)) : $faults;
    }

    /**
     * The values as they are kept: every name the type states, a name left out at the value it starts from.
     *
     * @param  HardwareType  $type  The piece's type.
     * @param  array<array-key, mixed>  $sent  Values that passed {@see faults()}, by name.
     * @return array<string, int|string|null>
     */
    public static function kept(HardwareType $type, array $sent): array
    {
        $kept = [];
        foreach ($type->settings() as $setting) {
            $value = array_key_exists($setting->name, $sent) ? $sent[$setting->name] : $setting->default;
            $kept[$setting->name] = $setting->kept(is_int($value) || is_string($value) ? $value : null);
        }

        return $kept;
    }

    /**
     * The values as they are answered: every name the type states, from what is kept, a name kept nowhere
     * at the value it starts from. A name kept that the type no longer states is left out.
     *
     * @param  HardwareType  $type  The piece's type.
     * @param  ?array<array-key, mixed>  $stored  What the piece's record keeps; null for nothing set.
     * @return array<string, int|string|null>
     */
    public static function answered(HardwareType $type, ?array $stored): array
    {
        $answered = [];
        foreach ($type->settings() as $setting) {
            $value = $stored !== null && array_key_exists($setting->name, $stored) ? $stored[$setting->name] : $setting->default;
            $answered[$setting->name] = is_int($value) || is_string($value) ? $value : null;
        }

        return $answered;
    }
}
