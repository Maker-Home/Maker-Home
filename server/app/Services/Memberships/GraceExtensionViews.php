<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Models\Memberships\GraceExtension;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Memberships\GraceExtensionView;
use App\Support\Memberships\MembershipDetails;

/**
 * The extensions of grace in force for a page of memberships, with who made each (docs/design.md PAY-26):
 * the rows, the admins and the keys each read once for the page, so a page costs a fixed number of
 * statements whatever its length.
 */
final readonly class GraceExtensionViews
{
    /**
     * @param  GraceExtensionService  $extensions  The extensions in force.
     * @param  IntegrationKeyService  $keys  The public ids of the keys that made them.
     */
    public function __construct(
        private GraceExtensionService $extensions,
        private IntegrationKeyService $keys,
    ) {}

    /**
     * The extension in force on a day for each of some memberships, as their facts decide it
     * ({@see MembershipDetails::extensionInForceOn()}).
     *
     * @param  array<int, MembershipDetails>  $details  The memberships' facts, by their row keys.
     * @param  string  $day  The day, `Y-m-d`.
     * @return array<int, GraceExtensionView> By the membership's row key; one with none in force is left out.
     */
    public function inForceOn(array $details, string $day): array
    {
        $inForce = [];
        foreach ($details as $membershipKey => $theirs) {
            $key = $theirs->extensionInForceOn($day);
            if ($key !== null) {
                $inForce[$membershipKey] = $key;
            }
        }
        $rows = $this->extensions->byKeys(array_values($inForce));
        if ($rows === []) {
            return [];
        }
        $personKeys = array_values(array_unique(array_filter(array_map(static fn (GraceExtension $row): ?int => $row->extended_by_person_id, $rows), static fn (?int $key): bool => $key !== null)));
        $people = $personKeys === [] ? [] : Person::query()->whereKey($personKeys)->get()->keyBy('id')->all();
        $keys = $this->keys->referencesOf(array_values(array_map(static fn (GraceExtension $row): ?int => $row->extended_by_integration_key_id, $rows)));
        $views = [];
        foreach ($inForce as $membershipKey => $rowKey) {
            $row = $rows[$rowKey] ?? null;
            if ($row === null) {
                continue;
            }
            $views[$membershipKey] = new GraceExtensionView(
                $row,
                $row->extended_by_person_id === null ? null : ($people[$row->extended_by_person_id] ?? null),
                $row->extended_by_integration_key_id === null ? null : ($keys[$row->extended_by_integration_key_id] ?? null),
            );
        }

        return $views;
    }
}
