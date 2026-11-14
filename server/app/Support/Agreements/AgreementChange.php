<?php

declare(strict_types=1);

namespace App\Support\Agreements;

/**
 * What changes of an agreement (docs/design.md AGR-1, AGR-3): each field sent, and nothing else. Its key
 * and its versions never change.
 */
final readonly class AgreementChange
{
    /**
     * @param  ?string  $name  Its new name; null to keep it.
     * @param  ?bool  $holdsMemberships  Whether it holds memberships from now on; null to keep it as it is.
     * @param  bool  $setsLifetime  Whether the lifetime of a signature is sent.
     * @param  ?int  $signatureLifetimeDays  The lifetime sent; null for one that never runs out.
     */
    public function __construct(
        public ?string $name = null,
        public ?bool $holdsMemberships = null,
        public bool $setsLifetime = false,
        public ?int $signatureLifetimeDays = null,
    ) {}
}
