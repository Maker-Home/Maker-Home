<?php

declare(strict_types=1);

namespace Tests\Support\Api\People;

use App\Support\Refusal;

/**
 * Rename the thing a record of the path holds, an operation that exists only in the tests: the rename of
 * {@see RenameThing}, given the thing out of a record that is not a model.
 *
 * It exists only for the tests.
 */
final readonly class RenameHeldThing
{
    /**
     * @param  RenameThing  $rename  The rename.
     */
    public function __construct(private RenameThing $rename) {}

    /**
     * Rename it.
     *
     * @param  ChangeSampleRequest  $input  The new name.
     * @param  HeldThing  $heldThingId  The record that holds the thing.
     *
     * @throws \PDOException On a try the script fails.
     */
    public function __invoke(ChangeSampleRequest $input, HeldThing $heldThingId): RunAgainResource|Refusal
    {
        return ($this->rename)($input, $heldThingId->thing);
    }
}
