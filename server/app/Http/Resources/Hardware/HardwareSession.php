<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

use App\Support\PublicId;

/**
 * The open tool session a piece of hardware's working key opened (docs/design.md ACC-9, HW-7), naming
 * nobody: by it a reader that restarted learns the session it holds, and ends it.
 */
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
