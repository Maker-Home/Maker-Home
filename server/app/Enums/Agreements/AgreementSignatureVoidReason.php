<?php

declare(strict_types=1);

namespace App\Enums\Agreements;

/**
 * Why a signature no longer counts (docs/design.md AGR-2, MEM-14). It stays on record as it was written.
 */
enum AgreementSignatureVoidReason: string
{
    /**
     * The record that typed it while registering was merged into another, and its sign-in was not the one
     * kept: it was signed before the email address was confirmed, so it is never counted as the kept
     * record's own (D214).
     */
    case MergedRecord = 'mergedRecord';
}
