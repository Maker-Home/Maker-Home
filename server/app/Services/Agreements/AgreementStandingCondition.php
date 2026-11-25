<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Contracts\Memberships\StandingCondition;
use App\Models\Agreements\AgreementSignature;
use App\Models\Agreements\AgreementSignatureVoid;
use App\Support\Agreements\AgreementsSettings;
use App\Support\Database\UnionInChunks;
use App\Support\Memberships\CoverStart;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Agreements hold a membership at pending until they are signed (docs/design.md MEM-6, MIG-24, R188, the
 * plan's decision 44).
 *
 * A cover is held only until each agreement it is held to ({@see AgreementHolds}, the one answer to
 * which: those required on the day it began, where it began on or after the day agreements took effect
 * here, {@see AgreementsSettings::HOLD_MEMBERSHIPS_FROM}) has been signed once for that person, by a
 * moment no later than the one asked about. Once signed, nothing returns the person to pending: not a
 * guardian's signature that stops counting at 18, not one that runs out, not a new version, not a new
 * agreement. A person can so be not current and still in good standing. With the setting empty, nobody is
 * held.
 *
 * The signatures are read from the times kept, so a day in the past is answered by who had signed by
 * then; which agreements a cover is held to is read from the agreements and the setting as they are now
 * (a hold switched off and on again holds from its new day). Every cover asked about, at every moment
 * asked, is answered in three reads.
 */
final readonly class AgreementStandingCondition implements StandingCondition
{
    /**
     * @param  AgreementHolds  $holds  Which agreements a cover is held to.
     */
    public function __construct(private AgreementHolds $holds) {}

    /**
     * The covers held at pending at each of some moments: which agreements hold from which day is read
     * once, and the signatures made by each moment of each moment's people in one statement for them all.
     *
     * @param  list<array{covers: list<CoverStart>, at: \DateTimeImmutable}>  $asked  At each moment, each person with the day their cover began.
     * @return list<list<CoverStart>>
     */
    #[\Override]
    public function heldPendingAt(array $asked): array
    {
        $none = array_fill(0, count($asked), []);
        $required = array_any($asked, static fn (array $one): bool => $one['covers'] !== []) ? $this->holds->requiredFrom() : [];
        if ($required === []) {
            return $none;
        }
        $earliest = min($required);
        $counted = array_map(static fn (array $one): array => ['covers' => array_values(array_filter($one['covers'], static fn (CoverStart $cover): bool => $cover->beganOn >= $earliest)), 'at' => $one['at']], $asked);
        $signed = $this->signedBy($counted);
        $held = $none;
        foreach ($counted as $position => $one) {
            foreach ($one['covers'] as $cover) {
                foreach ($required as $agreementId => $requiredFrom) {
                    if ($requiredFrom <= $cover->beganOn && ! isset($signed[$position][$cover->personKey][$agreementId])) {
                        $held[$position][] = $cover;

                        continue 2;
                    }
                }
            }
        }

        return $held;
    }

    /**
     * The agreements each of some people has a signature of, made by each moment asked, whoever signed it
     * and whether or not it still counts for currency, but for one a merge voided, which was never theirs:
     * every moment's in one statement, or a few where they are many ({@see UnionInChunks}).
     *
     * @param  list<array{covers: list<CoverStart>, at: \DateTimeImmutable}>  $asked  At each moment, the covers of the people asked of.
     * @return array<int, array<int, array<int, true>>> By the position of what was asked, then the people's row keys, then the agreements'.
     */
    private function signedBy(array $asked): array
    {
        $queries = [];
        foreach ($asked as $position => $one) {
            $personKeys = array_values(array_unique(array_map(static fn (CoverStart $cover): int => $cover->personKey, $one['covers'])));
            if ($personKeys === []) {
                continue;
            }
            $queries[] = AgreementSignature::query()
                ->join('document_versions', 'document_versions.id', '=', 'agreement_signatures.document_version_id')
                ->whereIn('agreement_signatures.person_id', $personKeys)
                ->where('agreement_signatures.signed_at', '<=', $one['at']->format(AgreementSignatures::MOMENT_FORMAT))
                ->whereNotIn('agreement_signatures.id', AgreementSignatureVoid::query()->select('agreement_signature_id'))
                ->distinct()
                ->getQuery()
                ->select(['agreement_signatures.person_id', 'document_versions.document_id'])
                ->selectRaw('?::integer as asked', [$position]);
        }
        $signed = [];
        foreach (UnionInChunks::rows($queries, static fn (QueryBuilder $union): array => $union->get()->all()) as $row) {
            $signed[(int) $row->asked][(int) $row->person_id][(int) $row->document_id] = true;
        }

        return $signed;
    }
}
