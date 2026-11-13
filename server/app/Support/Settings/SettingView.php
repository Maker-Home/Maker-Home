<?php

declare(strict_types=1);

namespace App\Support\Settings;

use App\Support\SettingDeclaration;

/**
 * One declared setting as an admin is shown it (docs/design.md OPS-16, SEC-4): whether it is a secret,
 * whether a value has been stored, and its value, which is never given for a secret.
 */
final readonly class SettingView
{
    /**
     * @param  SettingDeclaration  $declaration  The setting as its part declares it.
     * @param  bool  $secret  Whether it is kept encrypted: declared a secret, or stored encrypted once.
     * @param  bool  $isSet  Whether a value has been stored; otherwise it reads its declared default.
     * @param  string|int|bool|array<array-key, mixed>|null  $value  The value in force; null for a secret.
     * @param  ?\DateTimeImmutable  $updatedAt  When the stored value was last changed; null when none is stored.
     */
    public function __construct(
        public SettingDeclaration $declaration,
        public bool $secret,
        public bool $isSet,
        public string|int|bool|array|null $value,
        public ?\DateTimeImmutable $updatedAt,
    ) {}
}
