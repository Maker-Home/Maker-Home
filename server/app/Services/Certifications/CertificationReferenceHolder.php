<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The certifications' references to people, for a merge (docs/design.md MEM-14, CERT-6): a holding names
 * its holder and who revoked it, and a grant who granted it. Each moves to the person kept. Where both
 * people hold one certification, the holding that counts longer stays and the other is revoked, so the
 * person kept holds one. A merge removes nothing.
 *
 * A holding of a certification that carries permissions as stored, revoked or not, moves only in a merge
 * a system admin makes (PRM-7, MEM-14): a holding moved could be renewed on the person kept without the
 * guard on granting it, so any other caller is refused before anything is written, the words naming the
 * certification. A merge nobody calls, as a fixture builds sample data, is not asked.
 */
final readonly class CertificationReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  CertificationHoldings  $holdings  Moves the holdings and grants.
     * @param  CertificationSources  $sources  Whether a certification carries permissions as stored.
     * @param  PermissionAnswer  $permissions  Whether the caller holds the global admin permission.
     */
    public function __construct(
        private CertificationHoldings $holdings,
        private CertificationSources $sources,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * Refused with `roleHolder` where the person merged holds a certification that carries permissions, not
     * revoked, and the caller does not hold the global admin permission.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        if ($merge->by === null) {
            return null;
        }
        $held = Certification::query()->whereNull('retired_at')
            ->whereIn('id', CertificationHolding::query()->where('person_id', $merge->from->id)->whereNull('revoked_at')->select('certification_id'))
            ->orderBy('name')->orderBy('id')->get()->all();
        $carrying = array_values(array_filter($held, fn (Certification $certification): bool => $this->sources->carriesAsStored($certification)));
        if ($carrying === [] || $this->permissions->holdsForEveryRecord($merge->by, Permission::SystemGlobalAdmin) === true) {
            return null;
        }

        return new Refusal(
            RefusalCode::RoleHolder,
            "The record merged away holds {$carrying[0]->name}, which carries permissions, so a system admin merges them.",
            'The person merged holds a certification that carries permissions, and only a holder of system.globalAdmin moves it (PRM-7, MEM-14).',
        );
    }

    /**
     * Move the merged person's holdings and the grants and revocations they made to the person kept.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $this->holdings->moveReferences($merge);
    }
}
