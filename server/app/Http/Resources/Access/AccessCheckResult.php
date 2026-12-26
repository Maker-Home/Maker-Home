<?php

declare(strict_types=1);

namespace App\Http\Resources\Access;

use App\Enums\Access\AccessReason;
use App\Http\Resources\Reference;
use App\Support\Access\AccessCheckOutcome;
use App\Support\Access\AccessUnlock;
use App\Support\Access\AgreementNotCurrent;
use App\Support\Contract\Example;
use App\Support\Contract\References;

/**
 * The answer of the access check (ACC-8, API-11): one small flat answer, every field
 * always present, for every decision, allowed or refused. A caller branches on whether it was allowed
 * alone, and may show the two lines. It never holds the credential sent, a person's id, legal name,
 * contact details or plan, or anything of another person; a refusal never names the person. A key of
 * legacy hardware is given the bare answer ({@see bare()}): its answer crosses the building's network in
 * the clear (SEC-68).
 */
#[Example(['allowed' => true, 'reason' => '', 'line1' => 'Sample Person', 'line2' => 'Go ahead', 'sessionId' => 'Tq3vXm8K', 'seconds' => 14400, 'missingAgreements' => [], 'unlockedUntil' => null])]
final readonly class AccessCheckResult
{
    /**
     * @param  bool  $allowed  The decision: whether the person may come in. A latch follows this alone. For
     *                         `unlock`, whether the reader's place is kept unlocked now, with `unlockedUntil`.
     * @param  AccessReason  $reason  Empty when allowed, and for `unlock`; otherwise why not, one fixed code. A caller
     *                                that does not know a code treats it as any refusal and shows the
     *                                two lines.
     * @param  string  $line1  The first line to show, at most 20 characters: for an allowed answer
     *                         the person's display name, cut to fit with … at its end; for a refusal
     *                         what is wrong, naming nobody. Empty only in the bare answer, which a
     *                         key of legacy hardware is given, and in the answer to `unlock`, which
     *                         shows nothing.
     * @param  string  $line2  The second line to show, at most 20 characters: what to do next, or a
     *                         notice such as a payment overdue.
     * @param  string  $sessionId  The id of the session at a tool the check opened, extended or ended. An
     *                             allowed answer at a tool opens a session, or extends the holder's own
     *                             on a tool that runs on only, and gives its id. A scan off by the holder
     *                             at the reader that opened it, on a tool that runs on and off, ends it
     *                             and is answered not allowed, with reason `sessionEnded`, the same id,
     *                             "Session ended" and how long it ran: a reader that holds that session
     *                             switches its tool off, and one that does not hold it leaves its tool as
     *                             it is, so an answer that is not allowed never switches a tool on. Empty
     *                             where the check touched no session, as at an area or for any other
     *                             refusal, and a caller ends no session for an empty id.
     * @param  int  $seconds  How long the session runs from now, in seconds: the tool's time, for a
     *                        session opened or extended. 0 for a scan off, which ended it, and where no
     *                        session was opened, when the caller holds its latch for the time in its
     *                        own settings.
     * @param  list<Reference>  $missingAgreements  Each agreement the place requires that the person is not
     *                                              current in, by its title at its current version, in the
     *                                              place's order: empty unless the reason is `agreementMissing`.
     * @param  ?\DateTimeInterface  $unlockedUntil  For `unlock`, the moment the reader's place stops being kept
     *                                              unlocked by itself, for a session or by an admin's unlock, its
     *                                              end not included: the reader holds its latch until then, and
     *                                              asks again while it holds. Null where the place is locked, for a
     *                                              caller that is no hardware holding a latch at a place, and for
     *                                              `start` and `ask`.
     */
    public function __construct(
        public bool $allowed,
        public AccessReason $reason,
        public string $line1,
        public string $line2,
        public string $sessionId,
        public int $seconds,
        #[References('document')] public array $missingAgreements,
        public ?\DateTimeInterface $unlockedUntil = null,
    ) {}

    /**
     * The answer for a check, with the tool session it opened, extended or ended. The agreements not
     * signed are named only where they are the reason given: a check answers its first reason alone.
     */
    public static function of(AccessCheckOutcome $outcome): self
    {
        return new self($outcome->result->allowed, $outcome->result->reason(), $outcome->lines->line1, $outcome->lines->line2, $outcome->sessionId, $outcome->seconds, $outcome->result->reason() === AccessReason::AgreementMissing ? array_map(static fn (AgreementNotCurrent $agreement): Reference => Reference::byId($agreement->id, $agreement->title), $outcome->result->missingAgreements) : []);
    }

    /**
     * The answer to an unlock: whether the reader's place is kept unlocked now, and until when. It names no
     * person, so a legacy reader is given it whole.
     */
    public static function unlock(?AccessUnlock $unlock): self
    {
        return new self($unlock !== null, AccessReason::None, '', '', '', 0, [], $unlock?->until);
    }

    /**
     * The bare answer (ACC-8, ACC-21, SEC-68), for a key of hardware whose type states plain HTTP, for a
     * start and for an ask, wherever it calls from: whether it was allowed, and every other field present
     * and empty, so nothing about the person crosses the network in the clear. The access record keeps
     * the whole decision all the same.
     */
    public static function bare(AccessCheckOutcome $outcome): self
    {
        return new self($outcome->result->allowed, AccessReason::None, '', '', '', 0, []);
    }
}
