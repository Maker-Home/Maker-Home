<?php

declare(strict_types=1);

namespace App\Support\Violations;

use App\Support\Files\FileRefused;
use App\Support\Refusal;

/**
 * Thrown inside the transaction that adds a file to a violation when the file is not kept, so the
 * transaction rolls back whole and the refusal is answered (docs/design.md VIO-2, SEC-17).
 */
final class ViolationFileRefused extends \RuntimeException
{
    /**
     * @param  FileRefused|Refusal  $refusal  Why the file was not kept.
     */
    public function __construct(public readonly FileRefused|Refusal $refusal)
    {
        parent::__construct($refusal instanceof Refusal ? $refusal->devMessage : $refusal->reason->value);
    }
}
