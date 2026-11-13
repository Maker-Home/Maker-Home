<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Every setting the parts declare, by name: one per process, bound as a singleton.
 *
 * A part declares its settings in its own service provider. Declaring one name twice is a bug in a part
 * and throws, so two parts cannot disagree about one setting.
 */
final class SettingDeclarations
{
    /** @var array<string, SettingDeclaration> */
    private array $declarations = [];

    /**
     * Declare one setting.
     *
     * @param  SettingDeclaration  $declaration  The setting.
     *
     * @throws \LogicException When the name is already declared.
     */
    public function declare(SettingDeclaration $declaration): void
    {
        if (isset($this->declarations[$declaration->name])) {
            throw new \LogicException("The setting {$declaration->name} is declared twice.");
        }
        $this->declarations[$declaration->name] = $declaration;
    }

    /**
     * One declaration.
     *
     * @param  string  $name  The setting's name.
     * @return ?SettingDeclaration Null when nothing declares it.
     */
    public function find(string $name): ?SettingDeclaration
    {
        return $this->declarations[$name] ?? null;
    }

    /**
     * Every declaration, by name.
     *
     * @return array<string, SettingDeclaration>
     */
    public function all(): array
    {
        return $this->declarations;
    }
}
