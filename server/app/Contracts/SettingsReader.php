<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Support\DeclaredDefaultSettings;

/**
 * Reads the system's settings (docs/design.md OPS-16).
 *
 * A setting is declared before it is read, with its type, so each getter answers only for a setting of
 * its own type. A secret setting comes back decrypted. Writing is not here: a reader cannot change
 * anything. A binding that stores no settings answers every one with its declared default
 * ({@see DeclaredDefaultSettings}).
 */
interface SettingsReader
{
    /**
     * Whether a setting is declared.
     *
     * @param  string  $name  The setting's lowerCamelCase name.
     */
    public function has(string $name): bool;

    /**
     * A text setting.
     *
     * @param  string  $name  The setting's name.
     *
     * @throws \LogicException When the setting is not declared, or not declared as text.
     */
    public function text(string $name): string;

    /**
     * A whole-number setting.
     *
     * @param  string  $name  The setting's name.
     *
     * @throws \LogicException When the setting is not declared, or not declared as a whole number.
     */
    public function integer(string $name): int;

    /**
     * A yes-or-no setting.
     *
     * @param  string  $name  The setting's name.
     *
     * @throws \LogicException When the setting is not declared, or not declared as yes or no.
     */
    public function boolean(string $name): bool;

    /**
     * A structured setting, such as the age bands.
     *
     * @param  string  $name  The setting's name.
     * @return array<array-key, mixed> The decoded structure.
     *
     * @throws \LogicException When the setting is not declared, or not declared as structured.
     */
    public function structured(string $name): array;
}
