<?php

declare(strict_types=1);

namespace App\Http\Resources\Access;

use App\Enums\Access\ToolSessionEndReason;
use App\Enums\Access\ToolSessionMode;
use App\Http\Resources\Reference;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * One tool session, as the API gives it (ACC-9, ACC-13): a session an allowed check opened
 * at a tool, with the tool, the person, the hardware that opened it, how it runs, when it started and the
 * limit it ends by; and, worked out at each read from its own start and ends, whether it is open, when and
 * why it ended, whether its end was heard, and how long it ran. It never holds what was scanned. Each
 * record it names is given only to a caller who may be given that record, and is otherwise null, as for
 * none.
 */
#[Example(['id' => 'Bs5kD8tL', 'mode' => 'onOnly', 'startedAt' => '2030-05-04T18:30:00Z', 'endsAt' => '2030-05-04T22:30:00Z', 'endedAt' => null, 'endReason' => null, 'endReported' => false, 'open' => true, 'seconds' => 1260])]
final readonly class ToolSession
{
    /**
     * @param  PublicId  $id  The session's id, which the reader that opened it ends it by.
     * @param  ?Reference  $tool  The tool; null where the caller may not see that tool (`access.tool.view`).
     * @param  ?Reference  $person  Whom it is for; null where the caller may not see that person's name.
     * @param  ?Reference  $hardware  The hardware whose key opened it; null where the caller may not see that hardware (`access.hardware.view`).
     * @param  ToolSessionMode  $mode  How it runs, as the tool was set when it opened.
     * @param  \DateTimeInterface  $startedAt  When it started.
     * @param  \DateTimeInterface  $endsAt  The limit as it stands: when it ends where no end is heard first. An extension of a session that runs on only moves it.
     * @param  ?\DateTimeInterface  $endedAt  When it ended: the end heard, or its limit once that has passed; null while open. Derived.
     * @param  ?ToolSessionEndReason  $endReason  Why it ended; `timeUp` where its limit passed with no end heard; null while open. Derived.
     * @param  bool  $endReported  Whether its end was heard, from the reader or a scan off; false while open, and where its limit was taken. Derived.
     * @param  bool  $open  Whether it is open now: no end heard, and its limit not come. Derived.
     * @param  int  $seconds  How long it ran, or has run so far while open, in whole seconds. Derived.
     */
    public function __construct(
        public PublicId $id,
        #[References('tool')] public ?Reference $tool,
        #[References('person')] public ?Reference $person,
        #[References('hardware')] public ?Reference $hardware,
        public ToolSessionMode $mode,
        public \DateTimeInterface $startedAt,
        public \DateTimeInterface $endsAt,
        #[Derived] public ?\DateTimeInterface $endedAt,
        #[Derived] public ?ToolSessionEndReason $endReason,
        #[Derived] public bool $endReported,
        #[Derived] public bool $open,
        #[Derived] public int $seconds,
    ) {}
}
