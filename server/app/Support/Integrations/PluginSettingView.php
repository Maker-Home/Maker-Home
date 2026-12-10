<?php

declare(strict_types=1);

namespace App\Support\Integrations;

use App\Enums\Integrations\PluginSettingType;

/**
 * One of a plugin's settings as an admin may see it (docs/design.md INT-6): a secret's value is never
 * here, only whether it is set.
 */
final readonly class PluginSettingView
{
    /**
     * @param  string  $key  Its key.
     * @param  PluginSettingType  $type  Its type, as its manifest declares it.
     * @param  string  $description  What it is, as its manifest describes it.
     * @param  bool  $secret  Whether it is a secret, by its manifest or because it was stored encrypted.
     * @param  bool  $isSet  Whether it has a value.
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  Its value; a pick or a map of picks as kept (INT-17); always null for a secret.
     * @param  bool  $changeable  Whether an admin may change it here; false for a dev mode setting that the
     *                            site decides.
     */
    public function __construct(
        public string $key,
        public PluginSettingType $type,
        public string $description,
        public bool $secret,
        public bool $isSet,
        public string|int|float|bool|array|null $value,
        public bool $changeable = true,
    ) {}
}
