<?php

declare(strict_types=1);

namespace App\Support\Certifications;

use App\Contracts\Certifications\ClassCertifications;
use App\Support\PublicId;

/**
 * A certification as a session's attendance names it ({@see ClassCertifications}): its row key, its id and
 * its name.
 */
final readonly class ClassCertification
{
    /**
     * @param  int  $key  Its row key.
     * @param  PublicId  $id  Its id.
     * @param  string  $name  Its name.
     */
    public function __construct(
        public int $key,
        public PublicId $id,
        public string $name,
    ) {}
}
