<?php

declare(strict_types=1);

namespace App\Support\System;

use App\Support\Files\FileRefused;
use App\Support\Refusal;

/**
 * The organization's logo the stored files would not keep (docs/design.md OPS-9, SEC-17): thrown inside the
 * change that keeps it, so the logo's record and its audit entries are undone together, and caught by the
 * part that keeps it, which answers the refusal. It never leaves the system part.
 */
final class OrganizationLogoRefused extends \RuntimeException
{
    /**
     * @param  FileRefused|Refusal  $refusal  Why the file was not kept.
     */
    public function __construct(public readonly FileRefused|Refusal $refusal)
    {
        parent::__construct($refusal instanceof Refusal ? $refusal->devMessage : $refusal->reason->value);
    }
}
