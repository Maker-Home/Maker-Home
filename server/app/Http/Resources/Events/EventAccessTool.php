<?php

declare(strict_types=1);

namespace App\Http\Resources\Events;

use App\Http\Resources\Tools\ToolSummary;

/**
 * One tool that an event's registrations open, with whether it waits for an instructor (docs/design.md
 * EVT-34).
 */
final readonly class EventAccessTool
{
    /**
     * @param  ToolSummary  $tool  The tool.
     * @param  bool  $instructorFirst  Whether it opens only once an instructor has badged on to it or has checked the person in; false where it opens on the registration alone.
     */
    public function __construct(
        public ToolSummary $tool,
        public bool $instructorFirst,
    ) {}
}
