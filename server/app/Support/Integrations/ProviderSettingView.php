<?php

declare(strict_types=1);

namespace App\Support\Integrations;

/**
 * One of a provider's settings as an admin may see it (docs/design.md INT-6): a secret's value is never
 * here, only whether it is set.
 */
final readonly class ProviderSettingView
{
    /**
     * @param  string  $key  Its key.
     * @param  bool  $secret  Whether it is a secret, by its manifest or because it was stored encrypted.
     * @param  bool  $isSet  Whether it has a value.
     * @param  string|int|float|bool|null  $value  Its value; always null for a secret.
     */
    public function __construct(
        public string $key,
        public bool $secret,
        public bool $isSet,
        public string|int|float|bool|null $value,
    ) {}
}
