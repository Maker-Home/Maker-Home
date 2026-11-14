<?php

declare(strict_types=1);

namespace App\Support\Integrations;

use App\Enums\Integrations\ProviderSettingType;

/**
 * One of a provider's settings as an admin may see it (docs/design.md INT-6): a secret's value is never
 * here, only whether it is set.
 */
final readonly class ProviderSettingView
{
    /**
     * @param  string  $key  Its key.
     * @param  ProviderSettingType  $type  Its type, as its manifest declares it.
     * @param  string  $description  What it is, as its manifest describes it.
     * @param  bool  $secret  Whether it is a secret, by its manifest or because it was stored encrypted.
     * @param  bool  $isSet  Whether it has a value.
     * @param  string|int|float|bool|null  $value  Its value; always null for a secret.
     */
    public function __construct(
        public string $key,
        public ProviderSettingType $type,
        public string $description,
        public bool $secret,
        public bool $isSet,
        public string|int|float|bool|null $value,
    ) {}
}
