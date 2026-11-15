<?php

declare(strict_types=1);

namespace App\Support\Seams;

use App\Enums\SignIn\SinglePurposeLinkKind;

/**
 * Who answers whether the record of each kind of single-purpose link still stands (docs/design.md SEC-32):
 * the part that owns the kind's subject registers its answer here once, from its own service provider's
 * `boot()`. A link works only while its record stands, so whether a link still works is derived and never
 * stored, and a kind nobody owns yet works for no record. The answer is asked when a link is exchanged
 * and at every call its token makes, so a token stops the moment its record stops standing.
 *
 * A kind that works once is used up by its act, never by an opening, and the answer is the whole of that:
 * it turns false in the act's own transaction, the one that confirms the subscription or stops the
 * donation, so that the act is done once however many times the link was opened, and two presses at once
 * do it once, which the owner proves.
 */
final class SinglePurposeLinkKinds
{
    /** @var array<string, \Closure(string): bool> By the kind's value. */
    private array $owners = [];

    /**
     * Register the answer for one kind.
     *
     * @param  SinglePurposeLinkKind  $kind  The kind.
     * @param  \Closure(string): bool  $stands  Given the public id of a record of the kind's subject, whether
     *                                          it stands: the case is open, the subscription is asked for
     *                                          and not yet confirmed, the donation still recurs. For a kind
     *                                          that works once it is false from the act's own transaction
     *                                          on. It reads and never writes.
     *
     * @throws \LogicException When the kind has an owner already.
     */
    public function own(SinglePurposeLinkKind $kind, \Closure $stands): void
    {
        if (isset($this->owners[$kind->value])) {
            throw new \LogicException("The kind of link {$kind->value} has an owner already.");
        }
        $this->owners[$kind->value] = $stands;
    }

    /**
     * Whether a part answers for a kind.
     *
     * @param  SinglePurposeLinkKind  $kind  The kind.
     */
    public function isOwned(SinglePurposeLinkKind $kind): bool
    {
        return isset($this->owners[$kind->value]);
    }

    /**
     * Whether the record a link of a kind is for still stands; false where no part answers for the kind.
     *
     * @param  SinglePurposeLinkKind  $kind  The kind.
     * @param  string  $recordId  The public id of the record.
     */
    public function stands(SinglePurposeLinkKind $kind, string $recordId): bool
    {
        $stands = $this->owners[$kind->value] ?? null;

        return $stands !== null && $stands($recordId);
    }
}
