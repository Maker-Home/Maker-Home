<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * The open tool session a piece of hardware's working key opened (ACC-9, HW-7), naming
 * nobody: by it a reader that restarted learns the session it holds, and ends it.
 */
#[Example(['id' => 'Bs5kD8tL', 'startedAt' => '2030-05-04T18:30:00Z', 'endsAt' => '2030-05-04T22:30:00Z'])]
final readonly class HardwareSession
{
    /**
     * @param  PublicId  $id  The session's id, which the reader ends it by.
     * @param  \DateTimeInterface  $startedAt  When it started.
     * @param  \DateTimeInterface  $endsAt  The limit as it stands: when it ends where no end is heard first.
     */
    public function __construct(
        public PublicId $id,
        public \DateTimeInterface $startedAt,
        public \DateTimeInterface $endsAt,
    ) {}
}
