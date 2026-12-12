<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Contracts\Activity\ActivitySource;
use App\Enums\Activity\ActivityType;
use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\CertificationActivity;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Support\Activity\ActivityLine;
use App\Support\Api\CursorPager;
use App\Support\Api\MergedBound;
use Illuminate\Database\Eloquent\Builder;

/**
 * The certification lines of a person's activity (docs/design.md ADM-2, R525, CERT-4, CERT-9): each grant
 * of a certification to them, the first of a holding as granted and any later one as renewed, and each
 * revocation of one, read from the grants and the holdings this part keeps. Lines at one moment come by
 * their record's id, the greater first, compared byte by byte. A line names the certification and how it was granted, and never
 * a note or a reason, which the holding's own read gives.
 */
final readonly class CertificationActivitySource implements ActivitySource
{
    /**
     * The type of line it gives.
     */
    #[\Override]
    public function type(): ActivityType
    {
        return ActivityType::Certification;
    }

    /**
     * The permission that shows its lines: seeing the person's certifications.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::CertificationsCertificationHoldingView, Permission::CertificationsCertificationHoldingMineView];
    }

    /**
     * Its lines ask no reauthentication.
     */
    #[\Override]
    public function isReauthenticationRequired(): bool
    {
        return false;
    }

    /**
     * The person's grants and revocations, counted in two statements.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function count(Person $person): int
    {
        return CursorPager::cappedCount(self::grants($person)) + CursorPager::cappedCount(self::revocations($person));
    }

    /**
     * The person's grants, each with its holding and certification joined, in no order.
     *
     * @param  Person  $person  The person.
     * @return Builder<CertificationGrant>
     */
    private static function grants(Person $person): Builder
    {
        return CertificationGrant::query()
            ->join('certification_holdings', 'certification_holdings.id', '=', 'certification_grants.certification_holding_id')
            ->join('certifications', 'certifications.id', '=', 'certification_holdings.certification_id')
            ->where('certification_holdings.person_id', $person->id);
    }

    /**
     * The person's revoked holdings, each with its certification joined, in no order.
     *
     * @param  Person  $person  The person.
     * @return Builder<CertificationHolding>
     */
    private static function revocations(Person $person): Builder
    {
        return CertificationHolding::query()
            ->join('certifications', 'certifications.id', '=', 'certification_holdings.certification_id')
            ->where('certification_holdings.person_id', $person->id)
            ->whereNotNull('certification_holdings.revoked_at');
    }

    /**
     * The person's grants and revocations that the bound lets through, in its direction, at most the limit.
     *
     * @param  Person  $person  The person.
     * @param  MergedBound  $bound  Where the lines begin.
     * @param  int  $limit  The most lines to give.
     */
    #[\Override]
    public function listLines(Person $person, MergedBound $bound, int $limit): array
    {
        $grants = self::grants($person)
            ->select(['certification_grants.*', 'certifications.public_id as certification_public_id', 'certifications.name as certification_name'])
            ->selectRaw('EXISTS (SELECT 1 FROM certification_grants earlier WHERE earlier.certification_holding_id = certification_grants.certification_holding_id AND earlier.id < certification_grants.id) AS renews');
        $bound->keep($grants, 'certification_grants.granted_at', 'certification_grants.public_id');
        $revocations = self::revocations($person)
            ->select(['certification_holdings.*', 'certifications.public_id as certification_public_id', 'certifications.name as certification_name']);
        $bound->keep($revocations, 'certification_holdings.revoked_at', 'certification_holdings.public_id');
        $lines = [];
        foreach ($bound->ordered($grants, 'certification_grants.granted_at', 'certification_grants.public_id')->limit($limit)->get() as $grant) {
            $lines[] = new ActivityLine(
                (bool) $grant->getAttribute('renews') ? CertificationActivity::Renewed : CertificationActivity::Granted,
                $grant->granted_at->toDateTimeImmutable(),
                $grant->publicId(),
                ['certificationId' => (string) $grant->getAttribute('certification_public_id'), 'certification' => (string) $grant->getAttribute('certification_name'), 'method' => $grant->method->value],
            );
        }
        foreach ($bound->ordered($revocations, 'certification_holdings.revoked_at', 'certification_holdings.public_id')->limit($limit)->get() as $holding) {
            $lines[] = new ActivityLine(
                CertificationActivity::Revoked,
                ($holding->revoked_at ?? throw new \LogicException('A revocation has its moment.'))->toDateTimeImmutable(),
                $holding->publicId(),
                ['certificationId' => (string) $holding->getAttribute('certification_public_id'), 'certification' => (string) $holding->getAttribute('certification_name')],
            );
        }
        usort($lines, static fn (ActivityLine $one, ActivityLine $other): int => $bound->compare($one->at, $one->recordId->value, $other->at, $other->recordId->value));

        return array_slice($lines, 0, $limit);
    }
}
