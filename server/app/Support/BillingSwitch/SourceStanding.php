<?php

declare(strict_types=1);

namespace App\Support\BillingSwitch;

use App\Enums\BillingSwitch\SourceRenewal;

/**
 * What the import source says of one membership now (docs/design.md MIG-14, MIG-29): the records of it
 * that are live-linked here and lead to it, when the source last brought it, whether a run of the source
 * waits or runs, how its records say it renews and the last day they say it is paid through.
 */
final readonly class SourceStanding
{
    /**
     * @param  list<int>  $pluginIds  The sources a live link of it is from, by their plugin record.
     * @param  ?\DateTimeImmutable  $lastBroughtAt  When the source last brought it; null for never.
     * @param  bool  $runInProgress  Whether a run of one of those sources waits or runs now.
     * @param  SourceRenewal  $renewal  How its records say it renews: automatically where any says so, unknown where any says nothing or none is kept, and by hand only where every one says so.
     * @param  ?string  $paidThrough  The earliest last paid day its records give, `Y-m-d`; null where one gives none, or none is kept.
     */
    public function __construct(
        public array $pluginIds,
        public ?\DateTimeImmutable $lastBroughtAt,
        public bool $runInProgress,
        public SourceRenewal $renewal,
        public ?string $paidThrough,
    ) {}

    /**
     * Whether a live link leads to it from a source.
     */
    public function isLinked(): bool
    {
        return $this->pluginIds !== [];
    }
}
