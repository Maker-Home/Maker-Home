<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Contracts\Certifications\HeldCertifications;
use App\Enums\Certifications\CertificationState;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\People\Person;

/**
 * The certifications part's answer to what another part reads of a person's holdings (docs/design.md
 * CERT-6, SVC-11): a holding counts on a day where {@see CertificationStandings::condition()} finds it
 * current or due for renewal, the same condition the doors and the lists of holders read, and the last
 * day it is valid is {@see CertificationStandings::standing()}'s for that day. A revoked, expired or
 * lapsed holding does not count.
 */
final readonly class HeldCertificationReader implements HeldCertifications
{
    /**
     * @param  CertificationStandings  $standings  The condition of a holding that counts, and its last valid day.
     * @param  CertificationHoldings  $holdings  The last grant of each holding.
     * @param  Certifications  $certifications  Finds certifications.
     */
    public function __construct(
        private CertificationStandings $standings,
        private CertificationHoldings $holdings,
        private Certifications $certifications,
    ) {}

    /**
     * The certifications a person holds in a state that counts on a day, with each one's last valid day.
     *
     * @param  Person  $person  The person.
     * @param  list<int>  $certificationKeys  The certifications asked about, by their row keys.
     * @param  string  $day  The day, `Y-m-d`.
     * @return array<int, ?string>
     */
    #[\Override]
    public function countingOn(Person $person, array $certificationKeys, string $day): array
    {
        if ($certificationKeys === []) {
            return [];
        }
        [$current, $currentBindings] = $this->standings->condition(CertificationState::Current, $day);
        [$due, $dueBindings] = $this->standings->condition(CertificationState::DueForRenewal, $day);
        $holdings = array_values(CertificationHolding::query()
            ->select('certification_holdings.*')
            ->join('certifications', 'certifications.id', '=', 'certification_holdings.certification_id')
            ->where('certification_holdings.person_id', $person->id)
            ->whereIn('certification_holdings.certification_id', array_values(array_unique($certificationKeys)))
            ->whereRaw("({$current} OR {$due})", [...$currentBindings, ...$dueBindings])
            ->orderBy('certification_holdings.id')
            ->get()->all());
        $last = $this->holdings->lastGrants($holdings);
        $certifications = $this->certifications->byKeys(array_map(static fn (CertificationHolding $holding): int => $holding->certification_id, $holdings));
        $counting = [];
        foreach ($holdings as $holding) {
            $grant = $last[$holding->id] ?? null;
            $certification = $certifications[$holding->certification_id] ?? null;
            if ($grant !== null && $certification !== null) {
                $counting[$holding->certification_id] = $this->holdings->standingOf($holding, $certification, $grant, $day)->validUntil;
            }
        }

        return $counting;
    }

    /**
     * The certifications not deleted among some public ids.
     *
     * @param  list<string>  $publicIds  The ids as they arrived.
     * @return array<string, Certification>
     */
    #[\Override]
    public function inUse(array $publicIds): array
    {
        $found = [];
        foreach ($publicIds === [] ? [] : Certification::query()->whereIn('public_id', array_values(array_unique($publicIds)))->whereNull('retired_at')->get() as $certification) {
            $found[$certification->public_id] = $certification;
        }

        return $found;
    }

    /**
     * Some certifications by their row keys, deleted ones included.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, Certification>
     */
    #[\Override]
    public function byKeys(array $keys): array
    {
        return $this->certifications->byKeys($keys);
    }
}
