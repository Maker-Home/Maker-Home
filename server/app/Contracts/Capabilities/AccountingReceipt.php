<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * A receipt picture posted with a reimbursement (docs/design.md QBO-3, SEC-17): decrypted in memory for the
 * plugin's upload alone, and never written to disk.
 */
final readonly class AccountingReceipt
{
    /**
     * @param  string  $name  A file name for it, with its extension.
     * @param  string  $contentType  Its media type: image/png, image/jpeg or image/webp.
     * @param  string  $bytes  Its bytes.
     */
    public function __construct(
        public string $name,
        public string $contentType,
        #[\SensitiveParameter] public string $bytes,
    ) {}
}
