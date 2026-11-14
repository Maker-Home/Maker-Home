<?php

declare(strict_types=1);

namespace App\Support\SecondFactorPages;

use App\Support\Refusal;

/**
 * The step after the first factor refused to finish a sign-in that a page had begun inside its own
 * transaction (docs/design.md SEC-2): thrown so that the transaction rolls back whole, and caught by the
 * page that opened it, which answers with the refusal's page. It is an expected answer carried out of a
 * transaction, never a failure for the error log.
 */
final class StepRefused extends \RuntimeException
{
    /**
     * @param  Refusal  $refusal  What the step answered.
     */
    public function __construct(public readonly Refusal $refusal)
    {
        parent::__construct($refusal->devMessage);
    }
}
