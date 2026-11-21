<?php

declare(strict_types=1);

namespace Tests\Support\RateLimits;

use App\Contracts\SettingsReader;

/**
 * The settings a test's limiter reads: the application's own, with some whole numbers given in their
 * place, so that a test holds a class at a number of its own and every other part still reads the
 * settings the test's base keeps.
 */
final readonly class LimitSettings implements SettingsReader
{
    /**
     * @param  SettingsReader  $settings  The application's settings.
     * @param  array<string, int>  $numbers  Setting name to the whole number given in its place.
     */
    public function __construct(private SettingsReader $settings, private array $numbers) {}

    /**
     * Whether a setting is declared.
     *
     * @param  string  $name  The setting's name.
     */
    #[\Override]
    public function has(string $name): bool
    {
        return $this->settings->has($name);
    }

    /**
     * A text setting, as the application's settings read it.
     *
     * @param  string  $name  The setting's name.
     */
    #[\Override]
    public function text(string $name): string
    {
        return $this->settings->text($name);
    }

    /**
     * A whole-number setting: the number given in its place, or the application's.
     *
     * @param  string  $name  The setting's name.
     */
    #[\Override]
    public function integer(string $name): int
    {
        return $this->numbers[$name] ?? $this->settings->integer($name);
    }

    /**
     * A yes-or-no setting, as the application's settings read it.
     *
     * @param  string  $name  The setting's name.
     */
    #[\Override]
    public function boolean(string $name): bool
    {
        return $this->settings->boolean($name);
    }

    /**
     * A structured setting, as the application's settings read it.
     *
     * @param  string  $name  The setting's name.
     * @return array<array-key, mixed>
     */
    #[\Override]
    public function structured(string $name): array
    {
        return $this->settings->structured($name);
    }

    /**
     * A text setting as it is stored now, as the application's settings read it.
     *
     * @param  string  $name  The setting's name.
     */
    #[\Override]
    public function storedText(string $name): string
    {
        return $this->settings->storedText($name);
    }

    /**
     * A whole-number setting as it is stored now: the number given in its place, or the application's.
     *
     * @param  string  $name  The setting's name.
     */
    #[\Override]
    public function storedInteger(string $name): int
    {
        return $this->numbers[$name] ?? $this->settings->storedInteger($name);
    }

    /**
     * A structured setting as it is stored now, as the application's settings read it.
     *
     * @param  string  $name  The setting's name.
     * @return array<array-key, mixed>
     */
    #[\Override]
    public function storedStructured(string $name): array
    {
        return $this->settings->storedStructured($name);
    }
}
