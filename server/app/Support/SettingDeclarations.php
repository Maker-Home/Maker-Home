<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\SettingGroup;

/**
 * Every setting the parts declare, by name: one per process, bound as a singleton.
 *
 * A part declares its settings in its own service provider, naming the group of the admin screens each is
 * listed under. Declaring one name twice is a bug in a part and throws, so two parts cannot disagree about
 * one setting.
 */
final class SettingDeclarations
{
    /** @var array<string, SettingDeclaration> */
    private array $declarations = [];

    /** @var array<string, SettingGroup> The group each setting is listed under, by name. */
    private array $groups = [];

    /**
     * Declare one setting.
     *
     * @param  SettingDeclaration  $declaration  The setting.
     * @param  SettingGroup  $group  The group of the admin screens it is listed under.
     *
     * @throws \LogicException When the name is already declared.
     */
    public function declare(SettingDeclaration $declaration, SettingGroup $group): void
    {
        if (isset($this->declarations[$declaration->name])) {
            throw new \LogicException("The setting {$declaration->name} is declared twice.");
        }
        $this->declarations[$declaration->name] = $declaration;
        $this->groups[$declaration->name] = $group;
    }

    /**
     * The group a declared setting is listed under.
     *
     * @param  string  $name  The setting's name.
     *
     * @throws \LogicException When nothing declares it.
     */
    public function groupOf(string $name): SettingGroup
    {
        return $this->groups[$name] ?? throw new \LogicException("The setting {$name} is not declared.");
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
