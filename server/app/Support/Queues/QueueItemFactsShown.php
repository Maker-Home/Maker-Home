<?php

declare(strict_types=1);

namespace App\Support\Queues;

/**
 * Which of the facts that lead to where a queue item is worked a caller may see (docs/design.md QUE-2,
 * SEC-28, W-62), each as the permission function answers it for the screen that fact leads to: what a
 * security event was counted against, with the permission that reads what is limited; a fault's
 * plugin, with the one that reads plugins; and whether a line is the backup watch's, with the one
 * that reads backups.
 */
final readonly class QueueItemFactsShown
{
    /**
     * @param  bool  $subjects  Whether the caller may see what a security event was counted against.
     * @param  bool  $plugins  Whether the caller may see a fault's plugin.
     * @param  bool  $backups  Whether the caller may see that a line is the backup watch's.
     */
    public function __construct(
        public bool $subjects,
        public bool $plugins,
        public bool $backups,
    ) {}
}
