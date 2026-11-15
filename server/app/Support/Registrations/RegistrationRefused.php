<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Support\Refusal;

/**
 * A registration or a cancel was refused part way (docs/design.md EVT-3, EVT-7): thrown inside its own
 * transaction so every row it wrote is undone together, and caught by the registrations part, which
 * answers the refusal. It never leaves that part.
 */
final class RegistrationRefused extends \RuntimeException
{
    /**
     * @param  Refusal  $refusal  What was refused.
     */
    public function __construct(public readonly Refusal $refusal)
    {
        parent::__construct($refusal->devMessage);
    }
}
