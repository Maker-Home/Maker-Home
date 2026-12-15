<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\Enums\Sessions\SessionPlaceType;

/**
 * A place as a caller sent it (docs/design.md EVT-25, EVT-29): its type, and the link or the words, which
 * the events part resolves to an {@see SessionPlace}. An area's place names no area of its own: its areas are
 * the session's own ({@see SessionTimesInput::$areas}).
 */
final readonly class SessionPlaceInput
{
    /**
     * @param  SessionPlaceType  $type  Which of the three.
     * @param  ?string  $onlineLink  The link, for an online session.
     * @param  ?string  $words  The words, for a place elsewhere.
     */
    public function __construct(
        public SessionPlaceType $type,
        public ?string $onlineLink = null,
        public ?string $words = null,
    ) {}
}
