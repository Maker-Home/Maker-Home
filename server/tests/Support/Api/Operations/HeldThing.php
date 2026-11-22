<?php

declare(strict_types=1);

namespace Tests\Support\Api\Operations;

use Tests\Support\Audit\AuditedThing;

/**
 * A record of the path that is not a model and holds one, as a record that joins a model with what the path
 * says of it does: a thing of the audit tests, resolved with its twin loaded as a relation.
 */
final readonly class HeldThing
{
    /**
     * @param  AuditedThing  $thing  The thing it holds.
     */
    public function __construct(public AuditedThing $thing) {}
}
