<?php

declare(strict_types=1);

namespace App\Support\Announcements;

/**
 * What one run of the job that keeps the persistent places did (docs/design.md MSG-12): how many holdings
 * of a place it opened, how many texts it wrote, how many places it found a person had changed, how many
 * holdings failed, and how many it closed.
 */
final readonly class PersistentPlaceRun
{
    /**
     * @param  int  $opened  The holdings opened, a failed one among them.
     * @param  int  $written  The texts a transport took.
     * @param  int  $leftChanged  The places found changed by a person, and left as they are.
     * @param  int  $failed  The holdings that failed, opened failed or failed at a call.
     * @param  int  $closed  The holdings closed.
     */
    public function __construct(
        public int $opened,
        public int $written,
        public int $leftChanged,
        public int $failed,
        public int $closed,
    ) {}

    /**
     * Whether it did anything at all.
     */
    public function didAnything(): bool
    {
        return ($this->opened + $this->written + $this->leftChanged + $this->failed + $this->closed) > 0;
    }
}
