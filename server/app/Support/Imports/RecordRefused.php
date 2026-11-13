<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Support\Refusal;

/**
 * A service refused a write the import made for one record (docs/design.md MIG-3). It is thrown inside
 * that record's own transaction so the record's writes are undone together, and caught by the import,
 * which counts the record as refused and goes on with the next. It never leaves the import.
 */
final class RecordRefused extends \RuntimeException
{
    /**
     * @param  Refusal  $refusal  What the service answered.
     */
    public function __construct(public readonly Refusal $refusal)
    {
        parent::__construct($refusal->devMessage);
    }
}
