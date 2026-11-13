<?php

declare(strict_types=1);

namespace App\Support\Secrets;

/**
 * What a derived key is for, and its current version.
 *
 * The part that owns a secret declares its purpose once, such as the settings' `settings` at version 1.
 * Raising the version replaces that one derived key and leaves the master key and every other purpose
 * as they are (SEC-64). The name and version together are the domain separator of the derivation, so
 * renaming a purpose loses everything encrypted under it.
 */
final readonly class KeyPurpose
{
    /**
     * @param  string  $name  A lowerCamelCase name, unique across the system.
     * @param  int  $version  The version new values are encrypted under, from 1 up.
     *
     * @throws \InvalidArgumentException When the name is not lowerCamelCase or the version is below 1.
     */
    public function __construct(
        public string $name,
        public int $version,
    ) {
        if (preg_match('/^[a-z][A-Za-z0-9]*$/', $name) !== 1) {
            throw new \InvalidArgumentException("A key purpose's name is lowerCamelCase.");
        }
        if ($version < 1) {
            throw new \InvalidArgumentException("A key purpose's version is a whole number from 1 up.");
        }
    }

    /**
     * The derivation context for one version of this purpose.
     *
     * @param  int  $version  The purpose version.
     */
    public function context(int $version): string
    {
        return 'makerHome.'.$this->name.'.v'.$version;
    }
}
