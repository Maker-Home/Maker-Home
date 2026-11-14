<?php

declare(strict_types=1);

namespace App\Support\Integrations;

use App\Enums\Integrations\PluginSettingType;

/**
 * One setting a plugin's manifest declares (docs/design.md INT-6).
 */
final readonly class ManifestSetting
{
    /**
     * @param  string  $key  Its key, lowerCamelCase.
     * @param  PluginSettingType  $type  Its type.
     * @param  bool  $secret  Whether it is a secret: stored encrypted and never shown again after entry.
     * @param  string  $description  What it is, for the admin screen.
     */
    public function __construct(
        public string $key,
        public PluginSettingType $type,
        public bool $secret,
        public string $description,
    ) {}
}
