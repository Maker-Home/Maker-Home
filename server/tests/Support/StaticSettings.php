<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\SettingsReader;

/**
 * Settings given as an array, for a test of a class that reads settings without a database.
 *
 * A setting's type is the type of the value given, so each getter answers only for its own type and a
 * test that reads a setting it did not give fails, as the real reader does for an undeclared one.
 */
final class StaticSettings implements SettingsReader
{
    /**
     * @param  array<string, string|int|bool|array<array-key, mixed>>  $values  Setting name to its value.
     */
    public function __construct(private array $values = []) {}

    /**
     * Change one setting for the rest of the test.
     *
     * @param  string  $name  The setting's name.
     * @param  string|int|bool|array<array-key, mixed>  $value  Its value.
     */
    public function set(string $name, string|int|bool|array $value): void
    {
        $this->values[$name] = $value;
    }

    /**
     * Whether the setting was given.
     *
     * @param  string  $name  The setting's name.
     */
    #[\Override]
    public function has(string $name): bool
    {
        return array_key_exists($name, $this->values);
    }

    /**
     * A text setting.
     *
     * @param  string  $name  The setting's name.
     *
     * @throws \LogicException When it was not given as text.
     */
    #[\Override]
    public function text(string $name): string
    {
        $value = $this->given($name);
        if (! is_string($value)) {
            throw new \LogicException("The setting {$name} is not text.");
        }

        return $value;
    }

    /**
     * A text setting as given now, which is what these settings store.
     *
     * @param  string  $name  The setting's name.
     *
     * @throws \LogicException When it was not given as text.
     */
    #[\Override]
    public function storedText(string $name): string
    {
        return $this->text($name);
    }

    /**
     * A whole-number setting as given now, which is what these settings store.
     *
     * @param  string  $name  The setting's name.
     *
     * @throws \LogicException When it is not a whole number.
     */
    #[\Override]
    public function storedInteger(string $name): int
    {
        return $this->integer($name);
    }

    /**
     * A structured setting as given now, which is what these settings store.
     *
     * @param  string  $name  The setting's name.
     * @return array<array-key, mixed>
     *
     * @throws \LogicException When it is not structured.
     */
    #[\Override]
    public function storedStructured(string $name): array
    {
        return $this->structured($name);
    }

    /**
     * A whole-number setting.
     *
     * @param  string  $name  The setting's name.
     *
     * @throws \LogicException When it was not given as a whole number.
     */
    #[\Override]
    public function integer(string $name): int
    {
        $value = $this->given($name);
        if (! is_int($value)) {
            throw new \LogicException("The setting {$name} is not a whole number.");
        }

        return $value;
    }

    /**
     * A yes-or-no setting.
     *
     * @param  string  $name  The setting's name.
     *
     * @throws \LogicException When it was not given as yes or no.
     */
    #[\Override]
    public function boolean(string $name): bool
    {
        $value = $this->given($name);
        if (! is_bool($value)) {
            throw new \LogicException("The setting {$name} is not yes or no.");
        }

        return $value;
    }

    /**
     * A structured setting.
     *
     * @param  string  $name  The setting's name.
     * @return array<array-key, mixed>
     *
     * @throws \LogicException When it was not given as a structure.
     */
    #[\Override]
    public function structured(string $name): array
    {
        $value = $this->given($name);
        if (! is_array($value)) {
            throw new \LogicException("The setting {$name} is not structured.");
        }

        return $value;
    }

    /**
     * The value given for a setting.
     *
     * @param  string  $name  The setting's name.
     * @return string|int|bool|array<array-key, mixed>
     *
     * @throws \LogicException When it was not given.
     */
    private function given(string $name): string|int|bool|array
    {
        if (! $this->has($name)) {
            throw new \LogicException("The setting {$name} is not declared.");
        }

        return $this->values[$name];
    }
}
