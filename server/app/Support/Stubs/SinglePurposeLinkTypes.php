<?php

declare(strict_types=1);

namespace App\Support\Stubs;

use App\Enums\SignIn\SinglePurposeLinkType;

/**
 * Who answers whether the record of each type of single-purpose link still stands (docs/design.md SEC-32):
 * the part that owns the type's subject registers its answer here once, from its own service provider's
 * `boot()`. A link works only while its record stands, so whether a link still works is derived and never
 * stored, and a type nobody owns yet works for no record. The answer is asked when a link is exchanged
 * and at every call its token makes, so a token stops the moment its record stops standing.
 *
 * A type that works once is used up by its act, never by an opening, and the answer is the whole of that:
 * it turns false in the act's own transaction, the one that confirms the subscription or stops the
 * donation, so that the act is done once however many times the link was opened, and two presses at once
 * do it once, which the owner proves.
 */
final class SinglePurposeLinkTypes
{
    /** @var array<string, \Closure(string): bool> By the type's value. */
    private array $owners = [];

    /**
     * Register the answer for one type.
     *
     * @param  SinglePurposeLinkType  $type  The type.
     * @param  \Closure(string): bool  $stands  Given the public id of a record of the type's subject, whether
     *                                          it stands: the case is open, the subscription is asked for
     *                                          and not yet confirmed, the donation still recurs. For a type
     *                                          that works once it is false from the act's own transaction
     *                                          on. It reads and never writes.
     *
     * @throws \LogicException When the type has an owner already.
     */
    public function own(SinglePurposeLinkType $type, \Closure $stands): void
    {
        if (isset($this->owners[$type->value])) {
            throw new \LogicException("The type of link {$type->value} has an owner already.");
        }
        $this->owners[$type->value] = $stands;
    }

    /**
     * Whether a part answers for a type.
     *
     * @param  SinglePurposeLinkType  $type  The type.
     */
    public function isOwned(SinglePurposeLinkType $type): bool
    {
        return isset($this->owners[$type->value]);
    }

    /**
     * Whether the record a link of a type is for still stands; false where no part answers for the type.
     *
     * @param  SinglePurposeLinkType  $type  The type.
     * @param  string  $recordId  The public id of the record.
     */
    public function stands(SinglePurposeLinkType $type, string $recordId): bool
    {
        $stands = $this->owners[$type->value] ?? null;

        return $stands !== null && $stands($recordId);
    }
}
