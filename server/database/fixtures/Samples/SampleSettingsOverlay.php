<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\SettingsReader;

/**
 * The organization's settings as a step of the sample set reads them, with some answered otherwise for that
 * step alone: so the set can make what a setting it leaves as it is would make, such as a referral rewarded
 * with credit while the organization rewards free months. It writes nothing, and every other setting is read
 * from the settings it wraps.
 */
final readonly class SampleSettingsOverlay implements SettingsReader
{
    /**
     * @param  SettingsReader  $settings  The settings it wraps.
     * @param  array<string, string|int|bool>  $values  The settings answered otherwise, by name.
     */
    public function __construct(private SettingsReader $settings, private array $values) {}

    /**
     * Whether the setting holds a value.
     *
     * @param  string  $name  The setting.
     */
    #[\Override]
    public function has(string $name): bool
    {
        return array_key_exists($name, $this->values) || $this->settings->has($name);
    }

    /**
     * A setting of text.
     *
     * @param  string  $name  The setting.
     */
    #[\Override]
    public function text(string $name): string
    {
        $value = $this->values[$name] ?? null;

        return is_string($value) ? $value : $this->settings->text($name);
    }

    /**
     * A setting of a whole number.
     *
     * @param  string  $name  The setting.
     */
    #[\Override]
    public function integer(string $name): int
    {
        $value = $this->values[$name] ?? null;

        return is_int($value) ? $value : $this->settings->integer($name);
    }

    /**
     * A setting that is true or false.
     *
     * @param  string  $name  The setting.
     */
    #[\Override]
    public function boolean(string $name): bool
    {
        $value = $this->values[$name] ?? null;

        return is_bool($value) ? $value : $this->settings->boolean($name);
    }

    /**
     * A structured setting, as the settings it wraps answer it.
     *
     * @param  string  $name  The setting.
     * @return array<array-key, mixed> The decoded structure.
     */
    #[\Override]
    public function structured(string $name): array
    {
        return $this->settings->structured($name);
    }

    /**
     * A stored setting of text, as the settings it wraps answer it.
     *
     * @param  string  $name  The setting.
     */
    #[\Override]
    public function storedText(string $name): string
    {
        return $this->settings->storedText($name);
    }

    /**
     * A stored setting of a whole number, as the settings it wraps answer it.
     *
     * @param  string  $name  The setting.
     */
    #[\Override]
    public function storedInteger(string $name): int
    {
        return $this->settings->storedInteger($name);
    }

    /**
     * A stored structured setting, as the settings it wraps answer it.
     *
     * @param  string  $name  The setting.
     * @return array<array-key, mixed> The decoded structure.
     */
    #[\Override]
    public function storedStructured(string $name): array
    {
        return $this->settings->storedStructured($name);
    }
}
