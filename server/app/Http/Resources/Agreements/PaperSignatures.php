<?php

declare(strict_types=1);

namespace App\Http\Resources\Agreements;

/**
 * The signatures a paper recorded, in order (docs/design.md AGR-7, AGR-8): the person's own first, where
 * the paper carries it, then a parent or guardian's, where it carries one. Each is a signature of its
 * own, with its own name as signed, and its scan is attached to it on its own.
 */
final readonly class PaperSignatures
{
    /**
     * @param  list<AgreementSignature>  $items  The signatures recorded: one, or two for a person under 18 whose paper carries both parts.
     */
    public function __construct(public array $items) {}
}
