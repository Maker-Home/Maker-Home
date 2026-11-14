<?php

declare(strict_types=1);

namespace App\Support\PrintedCodes;

use App\Models\PrintedCodes\PrintedCode;

/**
 * A printed code just made, with its text (docs/design.md ACC-4): the one moment the text exists outside
 * the hands of the person it is for.
 */
final readonly class PrintedCodeMade
{
    /**
     * @param  PrintedCode  $code  The code's record, saved.
     * @param  PrintedCodeText  $text  Its text, to be shown this once.
     */
    public function __construct(
        public PrintedCode $code,
        public PrintedCodeText $text,
    ) {}
}
