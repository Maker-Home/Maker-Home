<?php

declare(strict_types=1);

namespace App\Support\Registrations;

/**
 * Whether the person's side of a registration may write to its session's instructors now, and until when
 * (docs/design.md EVT-46), worked out when asked.
 */
final readonly class MessageWindow
{
    /**
     * @param  bool  $open  Whether they may write now: the registration is confirmed, its class names an
     *                      instructor, and its time for messages has not passed.
     * @param  ?\DateTimeImmutable  $until  When the session's time for messages ends; null for a session that names no instructor.
     */
    public function __construct(
        public bool $open,
        public ?\DateTimeImmutable $until,
    ) {}
}
