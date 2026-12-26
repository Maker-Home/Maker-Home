<?php

declare(strict_types=1);

namespace App\Http\Resources\Sessions;

use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\References;

/**
 * One tool that a session's registrations open, with whether it waits for an instructor, and how long it
 * is kept switched on for anyone (EVT-34, EVT-39).
 */
#[Example(['instructorFirst' => false, 'unlockSeconds' => null])]
final readonly class SessionAccessTool
{
    /**
     * @param  Reference  $tool  The tool.
     * @param  bool  $instructorFirst  Whether it opens only once an instructor has badged on to it or has checked the person in; false where it opens on the registration alone.
     * @param  ?int  $unlockSeconds  How long it stays switched on for anyone, with nobody signed in, in seconds from the opening of the window before the session; null where it stays locked (EVT-39).
     */
    public function __construct(
        #[References('tool')] public Reference $tool,
        public bool $instructorFirst,
        public ?int $unlockSeconds = null,
    ) {}
}
