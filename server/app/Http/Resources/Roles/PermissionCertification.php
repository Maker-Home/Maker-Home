<?php

declare(strict_types=1);

namespace App\Http\Resources\Roles;

use App\Enums\Contract\StringFormat;
use App\Enums\Permissions\GrantedWithin;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\PublicId;

/**
 * One certification that gives a person a permission, beside the roles that give it (PRM-3,
 * PRM-5, PRM-8, CERT-6): which, where it gives it, until when the person's holding counts and when it was
 * last used. The records it is given on, where it is not given everywhere, are the answer's limits, as for
 * a role held with a limit.
 */
#[Example(['certificationId' => 'Jx4pS9mC', 'name' => 'CNC router', 'within' => 'everywhere', 'countsUntil' => '2031-01-14', 'lastUsedAt' => '2030-05-04T18:30:00Z'])]
final readonly class PermissionCertification
{
    /**
     * @param  PublicId  $certificationId  The certification's id.
     * @param  ?string  $name  Its name; null for a caller who may not see the person's holding of it.
     * @param  GrantedWithin  $within  Where it gives the permission: everywhere, within its area, or within its program.
     * @param  ?string  $countsUntil  The last day the person's holding counts, the last day it is due for renewal; null where it never expires.
     * @param  ?\DateTimeInterface  $lastUsedAt  When the person last did something this holding allowed; null when never.
     */
    public function __construct(
        public PublicId $certificationId,
        public ?string $name,
        public GrantedWithin $within,
        #[Format(StringFormat::Date)] public ?string $countsUntil,
        #[Derived] public ?\DateTimeInterface $lastUsedAt,
    ) {}
}
