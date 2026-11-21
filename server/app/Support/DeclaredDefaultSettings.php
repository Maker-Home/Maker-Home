<?php

declare(strict_types=1);

namespace App\Support;

use App\Contracts\SettingsReader;
use App\Enums\SettingType;

/**
 * The settings reader until settings are stored: every declared setting answers with its default.
 *
 * Each getter answers only for a setting declared with its own type, as the stored reader will, so code
 * written against this reader keeps working when the settings part replaces it.
 */
final readonly class DeclaredDefaultSettings implements SettingsReader
{
    /**
     * @param  SettingDeclarations  $declarations  What the parts declared.
     */
    public function __construct(private SettingDeclarations $declarations) {}

    /**
     * Whether a setting is declared.
     *
     * @param  string  $name  The setting's name.
     */
    #[\Override]
    public function has(string $name): bool
    {
        return $this->declarations->find($name) !== null;
    }

    /**
     * A text setting's default.
     *
     * @param  string  $name  The setting's name.
     *
     * @throws \LogicException When it is not declared as text.
     */
    #[\Override]
    public function text(string $name): string
    {
        $default = $this->defaultOf($name, SettingType::Text);
        if (! is_string($default)) {
            throw new \LogicException("The setting {$name} is not text.");
        }

        return $default;
    }

    /**
     * A text setting's default: nothing is stored, so it is what is stored now as well.
     *
     * @param  string  $name  The setting's name.
     *
     * @throws \LogicException When it is not declared as text.
     */
    #[\Override]
    public function storedText(string $name): string
    {
        return $this->text($name);
    }

    /**
     * A whole-number setting's default: nothing is stored, so it is what is stored now as well.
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
     * A structured setting's default: nothing is stored, so it is what is stored now as well.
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
     * A whole-number setting's default.
     *
     * @param  string  $name  The setting's name.
     *
     * @throws \LogicException When it is not declared as a whole number.
     */
    #[\Override]
    public function integer(string $name): int
    {
        $default = $this->defaultOf($name, SettingType::Integer);
        if (! is_int($default)) {
            throw new \LogicException("The setting {$name} is not a whole number.");
        }

        return $default;
    }

    /**
     * A yes-or-no setting's default.
     *
     * @param  string  $name  The setting's name.
     *
     * @throws \LogicException When it is not declared as yes or no.
     */
    #[\Override]
    public function boolean(string $name): bool
    {
        $default = $this->defaultOf($name, SettingType::Boolean);
        if (! is_bool($default)) {
            throw new \LogicException("The setting {$name} is not yes or no.");
        }

        return $default;
    }

    /**
     * A structured setting's default.
     *
     * @param  string  $name  The setting's name.
     * @return array<array-key, mixed>
     *
     * @throws \LogicException When it is not declared as structured.
     */
    #[\Override]
    public function structured(string $name): array
    {
        $default = $this->defaultOf($name, SettingType::Structured);
        if (! is_array($default)) {
            throw new \LogicException("The setting {$name} is not structured.");
        }

        return $default;
    }

    /**
     * The default of a setting declared with the given type.
     *
     * @param  string  $name  The setting's name.
     * @param  SettingType  $type  The type the getter reads.
     * @return string|int|bool|array<array-key, mixed>
     *
     * @throws \LogicException When it is not declared, or declared with another type.
     */
    private function defaultOf(string $name, SettingType $type): string|int|bool|array
    {
        $declaration = $this->declarations->find($name);
        if ($declaration === null) {
            throw new \LogicException("The setting {$name} is not declared.");
        }
        if ($declaration->type !== $type) {
            throw new \LogicException("The setting {$name} is declared as {$declaration->type->value}, not {$type->value}.");
        }

        return $declaration->default;
    }
}
