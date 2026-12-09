<?php

declare(strict_types=1);

namespace App\Http\Resources\Reimbursements;

use App\Enums\Contract\StringFormat;
use App\Support\Contract\Format;
use App\Support\PublicId;

/**
 * A picture of a reimbursement request's receipt, as the API gives it (docs/design.md PAY-74, SEC-17): the URL
 * of its read, with its id, and its width and height, as its header gave them. Its bytes never change under
 * its id, and the read decides again who is given them.
 */
final readonly class ReimbursementReceipt
{
    /**
     * @param  PublicId  $id  The receipt's id.
     * @param  string  $url  The URL of `readReimbursementReceipt` for it.
     * @param  int  $width  Its width, in pixels.
     * @param  int  $height  Its height, in pixels.
     */
    public function __construct(
        public PublicId $id,
        #[Format(StringFormat::Uri)] public string $url,
        public int $width,
        public int $height,
    ) {}
}
