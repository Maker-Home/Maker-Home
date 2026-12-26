<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Enums\Sessions\SessionAskType;
use App\Support\Contract\Example;

/**
 * One thing a session asks of a person who comes, in the server's words (EVT-12, AGR-4,
 * AGE-4). It is stated here and checked at registration.
 */
#[Example(['type' => 'membersOnly', 'words' => 'Members only: join to register.'])]
final readonly class SessionAsk
{
    /**
     * @param  SessionAskType  $type  What type of thing.
     * @param  string  $words  What it asks, as a person reads it.
     */
    public function __construct(
        public SessionAskType $type,
        public string $words,
    ) {}
}
