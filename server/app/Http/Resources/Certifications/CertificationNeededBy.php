<?php

declare(strict_types=1);

namespace App\Http\Resources\Certifications;

use App\Models\Permissions\Role;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A role of a holding's holder that needs its certification (PRM-7, CERT-8): the role
 * counts for them only while the holding does, unless it carries the global admin permission, which keeps
 * working.
 */
#[Example(['roleId' => 'Lt4wQ9zN', 'name' => 'Shop steward'])]
final readonly class CertificationNeededBy
{
    /**
     * @param  PublicId  $roleId  The role's id.
     * @param  string  $name  What the role is called, as its record says at each read.
     */
    public function __construct(
        public PublicId $roleId,
        #[Derived] public string $name,
    ) {}

    /**
     * The answer for a role that needs it.
     *
     * @param  Role  $role  The role.
     */
    public static function of(Role $role): self
    {
        return new self($role->publicId(), $role->name);
    }
}
