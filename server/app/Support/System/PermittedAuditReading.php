<?php

declare(strict_types=1);

namespace App\Support\System;

use App\Contracts\AuditReadAllowance;
use App\Contracts\Authorizer;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Caller;
use App\Support\PublicId;

/**
 * What one caller may see of the trail (docs/design.md AUD-7, AUD-9, PRM-11, SEC-6, SEC-10): a person's
 * field's kept-apart values where the caller may see that field on that person today, by the same
 * visibility class an answer would carry it under, and nothing more. No permission of its own exists
 * for it: holding `system.auditEntry.view` lets a caller read the trail, and the permission function's
 * answer for the person says which values in it the caller reads.
 *
 * It asks the permission function once for each person a page names, and asks for the person kept
 * where the trail names a record merged since (R73). Made for one caller and one read.
 */
final class PermittedAuditReading implements AuditReadAllowance
{
    /** @var array<string, list<string>> A person's id, as the trail names them, to the classes the caller may see. */
    private array $visible = [];

    /**
     * @param  Caller  $caller  Who is reading.
     * @param  Authorizer  $permissions  The one permission function.
     * @param  PersonRepository  $people  The person a merged record's id leads to.
     */
    public function __construct(
        private readonly Caller $caller,
        private readonly Authorizer $permissions,
        private readonly PersonRepository $people,
    ) {}

    /**
     * Whether the caller may see the class on that person.
     *
     * @param  string  $personId  The person's public id, as the trail names them.
     * @param  VisibilityClass  $class  The class of the field.
     */
    #[\Override]
    public function canSee(string $personId, VisibilityClass $class): bool
    {
        if (! isset($this->visible[$personId])) {
            $kept = PublicId::fromText($this->people->resolveMergedIds([$personId])[$personId] ?? $personId);
            $this->visible[$personId] = $kept instanceof PublicId
                ? array_map(static fn (VisibilityClass $seen): string => $seen->value, $this->permissions->visibleClasses($this->caller, $kept))
                : [];
        }

        return in_array($class->value, $this->visible[$personId], true);
    }
}
