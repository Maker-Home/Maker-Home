<?php

declare(strict_types=1);

namespace App\Support\Feedback;

use App\Support\Refusal;

/**
 * A refusal part way through storing a feedback report (docs/design.md ADM-19), thrown so the whole
 * transaction is undone, the report and any file kept for it among it, and caught to answer the refusal.
 */
final class FeedbackReportRefused extends \RuntimeException
{
    /**
     * @param  Refusal  $refusal  The refusal.
     */
    public function __construct(public readonly Refusal $refusal)
    {
        parent::__construct($refusal->devMessage);
    }
}
