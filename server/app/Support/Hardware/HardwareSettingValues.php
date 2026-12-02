<?php

declare(strict_types=1);

namespace App\Support\Hardware;

use App\Enums\Catalogue\HardwareType;
use App\Enums\Hardware\HardwareSettingType;
use Closure;

/**
 * A piece of hardware's settings against its type's list (docs/design.md HW-17): the check of what is sent,
 * which replaces the whole, and the values as they are kept and answered, every name the type states
 * present, a name left out at the value it starts from.
 *
 * A secret is the one exception to the whole: left out, it keeps what it holds; null clears it; a text sets
 * it. Its text is kept apart, encrypted, and the values here hold in its place true where it is set and
 * null where it is empty, which is how it is answered to everyone but the piece's own key.
 */
final readonly class HardwareSettingValues
{
    /**
     * Why what was sent is not taken, by the name of the setting each fault is about; empty where it is.
     * A name the type does not state is a fault, a hardware setting is asked of the hardware it names, and a
     * rule across settings is asked only once every value passes its own.
     *
     * @param  HardwareType  $type  The piece's type.
     * @param  array<array-key, mixed>  $sent  The values sent, by name.
     * @param  array<string, int|string|bool|null>  $current  The piece's values as they stand, as {@see answered()} gives them, which a secret left out keeps.
     * @param  Closure(string): ?string  $hardwareFault  Why the hardware an id names cannot be a hardware setting's value, in words to the person; null where it can.
     * @return array<string, string>
     */
    public static function faults(HardwareType $type, array $sent, array $current, Closure $hardwareFault): array
    {
        $faults = [];
        $declared = [];
        foreach ($type->settings() as $setting) {
            $declared[$setting->name] = true;
            if (array_key_exists($setting->name, $sent)) {
                $value = $sent[$setting->name];
                $fault = $setting->fault($value);
                if ($fault === null && $setting->type === HardwareSettingType::Hardware && is_string($value)) {
                    $fault = $hardwareFault($value);
                }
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

        return $faults === [] ? $type->settingFaults(self::kept($type, $sent, $current)) : $faults;
    }

    /**
     * The values as they are kept: every name the type states, a name left out at the value it starts from,
     * and a secret as true where it is set and null where it is empty, one left out as it stands.
     *
     * @param  HardwareType  $type  The piece's type.
     * @param  array<array-key, mixed>  $sent  Values that passed {@see faults()}, by name.
     * @param  array<string, int|string|bool|null>  $current  The piece's values as they stand, as {@see answered()} gives them.
     * @return array<string, int|string|bool|null>
     */
    public static function kept(HardwareType $type, array $sent, array $current): array
    {
        $kept = [];
        foreach ($type->settings() as $setting) {
            if ($setting->type->isSecret()) {
                $kept[$setting->name] = array_key_exists($setting->name, $sent) ? (is_string($sent[$setting->name]) ? true : null) : (($current[$setting->name] ?? null) === true ? true : null);

                continue;
            }
            $value = array_key_exists($setting->name, $sent) ? $sent[$setting->name] : $setting->default;
            $kept[$setting->name] = $setting->kept(is_int($value) || is_string($value) ? $value : null);
        }

        return $kept;
    }

    /**
     * The secrets sent, by name: a text that sets one, or null that clears it. A secret left out is not here.
     *
     * @param  HardwareType  $type  The piece's type.
     * @param  array<array-key, mixed>  $sent  Values that passed {@see faults()}, by name.
     * @return array<string, ?string>
     */
    public static function secretsSent(HardwareType $type, array $sent): array
    {
        $secrets = [];
        foreach ($type->settings() as $setting) {
            if ($setting->type->isSecret() && array_key_exists($setting->name, $sent)) {
                $secrets[$setting->name] = is_string($sent[$setting->name]) ? $sent[$setting->name] : null;
            }
        }

        return $secrets;
    }

    /**
     * The values as they are answered: every name the type states, from what is kept, a name kept nowhere
     * at the value it starts from, and a secret as true where it is set and null where it is empty. A name
     * kept that the type no longer states is left out.
     *
     * @param  HardwareType  $type  The piece's type.
     * @param  ?array<array-key, mixed>  $stored  What the piece's record keeps; null for nothing set.
     * @return array<string, int|string|bool|null>
     */
    public static function answered(HardwareType $type, ?array $stored): array
    {
        $answered = [];
        foreach ($type->settings() as $setting) {
            $value = $stored !== null && array_key_exists($setting->name, $stored) ? $stored[$setting->name] : $setting->default;
            $answered[$setting->name] = match (true) {
                $setting->type->isSecret() => $value === true ? true : null,
                is_int($value) || is_string($value) => $value,
                default => null,
            };
        }

        return $answered;
    }
}
