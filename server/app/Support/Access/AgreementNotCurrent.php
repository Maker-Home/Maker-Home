<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Support\PublicId;

/**
 * An agreement a place requires that a person is not current in (docs/design.md ACC-30, ACC-2 step 5,
 * AGR-8), as the access decision found it: the agreement's id and its title at the version it stands at, so
 * a tool's read and an ask can name it.
 */
final readonly class AgreementNotCurrent
{
    /**
     * @param  PublicId  $id  The agreement's id.
     * @param  string  $title  Its title at its current version.
     */
    public function __construct(
        public PublicId $id,
        public string $title,
    ) {}
}
