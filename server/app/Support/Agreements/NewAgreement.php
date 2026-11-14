<?php

declare(strict_types=1);

namespace App\Support\Agreements;

/**
 * An agreement to make, with the text of its first version (docs/design.md AGR-1, AGR-3).
 */
final readonly class NewAgreement
{
    /**
     * @param  string  $key  Its key, lowerCamelCase, unique.
     * @param  string  $name  Its name.
     * @param  string  $text  The exact text of its first version.
     * @param  bool  $holdsMemberships  Whether a membership whose cover begins from tomorrow is held at
     *                                  pending until it is signed.
     * @param  ?int  $signatureLifetimeDays  Whole days a signature counts; null for one that never runs out.
     */
    public function __construct(
        public string $key,
        public string $name,
        public string $text,
        public bool $holdsMemberships,
        public ?int $signatureLifetimeDays,
    ) {}
}
