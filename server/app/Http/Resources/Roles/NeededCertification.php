<?php

declare(strict_types=1);

namespace App\Http\Resources\Roles;

use App\Models\Certifications\Certification;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A certification a role needs (PRM-7): a holding of the role counts only while the
 * holder's holding of it counts.
 */
#[Example(['certificationId' => 'Jx4pS9mC', 'name' => 'CNC router'])]
final readonly class NeededCertification
{
    /**
     * @param  PublicId  $certificationId  The certification's id.
     * @param  string  $name  What the certification is called, as its record says at each read.
     */
    public function __construct(
        public PublicId $certificationId,
        #[Derived] public string $name,
    ) {}

    /**
     * The answer for a certification a role needs.
     *
     * @param  Certification  $certification  The certification.
     */
    public static function of(Certification $certification): self
    {
        return new self($certification->publicId(), $certification->name);
    }
}
