<?php

declare(strict_types=1);

namespace App\Support\Documents;

use App\Support\Files\FileRefused;
use App\Support\Refusal;

/**
 * A version's PDF the stored files would not keep (docs/design.md AGR-1, SEC-17): thrown inside the change that
 * publishes the version, so the version, its audit entries and its announcement are undone together and nothing
 * is left of the publish, and caught by the part that publishes versions, which answers the refusal. It never
 * leaves that part. It carries why the file was refused, and never the file.
 */
final class VersionPdfRefused extends \RuntimeException
{
    /**
     * @param  FileRefused|Refusal  $refusal  Why the file was not kept.
     */
    public function __construct(public readonly FileRefused|Refusal $refusal)
    {
        parent::__construct($refusal instanceof Refusal ? $refusal->devMessage : $refusal->reason->value);
    }
}
