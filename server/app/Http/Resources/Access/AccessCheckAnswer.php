<?php

declare(strict_types=1);

namespace App\Http\Resources\Access;

use App\Enums\Access\AccessReason;
use App\Support\Access\AccessCheckOutcome;
use App\Support\Contract\Example;

/**
 * The answer of the access check (docs/design.md ACC-8, API-11): one small flat answer, every field
 * always present, for every decision, allowed or refused. A caller branches on whether it was allowed
 * alone, and may show the two lines. It never holds the credential sent, a person's id, legal name,
 * contact details or plan, or anything of another person; a refusal never names the person.
 */
#[Example(['allowed' => true, 'reason' => '', 'line1' => 'Sample Person', 'line2' => 'Go ahead', 'sessionId' => '', 'seconds' => 0])]
final readonly class AccessCheckAnswer
{
    /**
     * @param  bool  $allowed  The decision: whether the person may come in. A latch follows this alone.
     * @param  AccessReason  $reason  Empty when allowed; otherwise why not, one fixed code. A caller
     *                                that does not know a code treats it as any refusal and shows the
     *                                two lines.
     * @param  string  $line1  The first line to show, never empty, at most 20 characters: for an
     *                         allowed answer the person's display name, cut to fit with … at its
     *                         end; for a refusal what is wrong, naming nobody.
     * @param  string  $line2  The second line to show, at most 20 characters: what to do next, or a
     *                         notice such as a payment overdue.
     * @param  string  $sessionId  The id of the session the check opened; empty where none was opened,
     *                             and a caller ends no session for an empty id.
     * @param  int  $seconds  How long the session runs, in seconds; 0 where none was opened, and the
     *                        caller then holds its latch for the time in its own settings.
     */
    public function __construct(
        public bool $allowed,
        public AccessReason $reason,
        public string $line1,
        public string $line2,
        public string $sessionId,
        public int $seconds,
    ) {}

    /**
     * The answer for a check, which opens no session.
     *
     * @param  AccessCheckOutcome  $outcome  What the check came to.
     */
    public static function of(AccessCheckOutcome $outcome): self
    {
        return new self($outcome->answer->allowed, $outcome->answer->reason(), $outcome->lines->line1, $outcome->lines->line2, '', 0);
    }
}
