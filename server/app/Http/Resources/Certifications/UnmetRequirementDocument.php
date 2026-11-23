<?php

declare(strict_types=1);

namespace App\Http\Resources\Certifications;

use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * The agreement of a requirement a grant was made past (docs/design.md CERT-15): its id, and its title as it
 * stood when the grant was made.
 */
#[Example(['id' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'title' => 'Shop safety agreement'])]
final readonly class UnmetRequirementDocument
{
    /**
     * @param  PublicId  $id  The agreement's id.
     * @param  string  $title  Its title as it stood when the grant was made.
     */
    public function __construct(
        public PublicId $id,
        public string $title,
    ) {}
}
