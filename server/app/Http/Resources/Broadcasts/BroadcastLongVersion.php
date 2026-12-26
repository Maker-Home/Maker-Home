<?php

declare(strict_types=1);

namespace App\Http\Resources\Broadcasts;

use App\Support\Contract\Example;

/**
 * A broadcast's long version, as the API gives it (MSG-4, NTF-1): the subject and the body an
 * email is made from, as the admin wrote them.
 */
#[Example(['subject' => 'What is new at the shop in May', 'body' => 'The CNC router class runs every Saturday this month. Sign up on the calendar.'])]
final readonly class BroadcastLongVersion
{
    /**
     * @param  string  $subject  The subject line, never blank.
     * @param  string  $body  The body, plain text, shown as written.
     */
    public function __construct(
        public string $subject,
        public string $body,
    ) {}
}
