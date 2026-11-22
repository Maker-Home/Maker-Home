<?php

declare(strict_types=1);

namespace App\Support\People;

use App\Enums\People\PhotoSource;

/**
 * The picture a person is shown by (docs/design.md MEM-13): where it comes from, and when the one on file
 * now was kept, so a picture kept in place of another is a change of the person.
 */
final readonly class GivenPhoto
{
    /**
     * @param  PhotoSource  $source  The photo they gave, or their Gravatar.
     * @param  \DateTimeImmutable  $keptAt  When the picture on file now was kept.
     */
    public function __construct(
        public PhotoSource $source,
        public \DateTimeImmutable $keptAt,
    ) {}
}
