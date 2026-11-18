<?php

declare(strict_types=1);

namespace App\Http\Resources\Certifications;

use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * The class a grant came from (docs/design.md CERT-3, CERT-13): its id and its title.
 */
#[Example(['id' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'title' => 'Laser cutter basics'])]
final readonly class CertificationSourceEvent
{
    /**
     * @param  PublicId  $id  The class's id.
     * @param  string  $title  Its title, its course's name for a class.
     */
    public function __construct(
        public PublicId $id,
        public string $title,
    ) {}
}
