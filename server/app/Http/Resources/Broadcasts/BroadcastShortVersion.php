<?php

declare(strict_types=1);

namespace App\Http\Resources\Broadcasts;

use App\Support\Contract\Example;

/**
 * A broadcast's short version, as the API gives it (MSG-4, NTF-1): the body a text and a post to
 * a destination are made from, as the admin wrote it.
 */
#[Example(['body' => 'CNC router class every Saturday in May. Sign up on the calendar.'])]
final readonly class BroadcastShortVersion
{
    /**
     * @param  string  $body  The body, plain text, shown as written.
     */
    public function __construct(
        public string $body,
    ) {}
}
