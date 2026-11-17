<?php

declare(strict_types=1);

namespace App\Enums\IdentityChecks;

/**
 * What is kept of an identity document that was checked, the admin setting of MEM-18 (docs/design.md
 * MEM-18, D114, SEC-35). A change holds from then on.
 */
enum IdentityDocumentKeep: string
{
    /** The record alone: the type of document, who checked it and when. No image is taken or kept. */
    case Record = 'record';

    /** The record and an image of the document, encrypted (SEC-35). */
    case Image = 'image';
}
