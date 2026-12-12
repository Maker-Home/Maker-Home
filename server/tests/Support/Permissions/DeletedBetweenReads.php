<?php

declare(strict_types=1);

namespace Tests\Support\Permissions;

use App\Contracts\Permissions\CertificationGrantSources;
use App\Enums\Catalogue\Permission;
use App\Models\Certifications\Certification;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The real sources of a person's certifications, but for one thing: when the standings of the needed
 * certifications are asked, one certification is deleted first, as another request might delete it
 * between a reader's read of the certifications and its read of the standings.
 */
final readonly class DeletedBetweenReads implements CertificationGrantSources
{
    /**
     * @param  CertificationGrantSources  $real  The real sources, asked for everything.
     * @param  Certification  $deleted  The certification deleted before the standings are read.
     */
    public function __construct(private CertificationGrantSources $real, private Certification $deleted) {}

    /**
     * As the real sources say.
     *
     * @param  int  $personKey  The person's row key.
     */
    #[\Override]
    public function getCountingHoldingsQuery(int $personKey): ?Builder
    {
        return $this->real->getCountingHoldingsQuery($personKey);
    }

    /**
     * As the real sources say.
     *
     * @param  int  $personKey  The holder's row key.
     * @param  array<int, int>  $holdings  The holding's row key to its certification's.
     */
    #[\Override]
    public function listSourcesForHoldings(int $personKey, array $holdings): array
    {
        return $this->real->listSourcesForHoldings($personKey, $holdings);
    }

    /**
     * As the real sources say.
     *
     * @param  int  $personKey  The person's row key.
     */
    #[\Override]
    public function listSources(int $personKey): array
    {
        return $this->real->listSources($personKey);
    }

    /**
     * As the real sources say.
     *
     * @param  Permission  $permission  The permission.
     */
    #[\Override]
    public function listHolders(Permission $permission): array
    {
        return $this->real->listHolders($permission);
    }

    /**
     * As the real sources say.
     *
     * @param  Certification  $certification  The certification.
     */
    #[\Override]
    public function listGrants(Certification $certification): array
    {
        return $this->real->listGrants($certification);
    }

    /**
     * As the real sources say.
     *
     * @param  list<int>  $holdingKeys  The holdings' row keys.
     */
    #[\Override]
    public function getCountingHoldings(array $holdingKeys): array
    {
        return $this->real->getCountingHoldings($holdingKeys);
    }

    /**
     * As the real sources say.
     *
     * @param  int  $personKey  The person's row key.
     * @param  Permission  $permission  The permission refused.
     */
    #[\Override]
    public function listStoppedSources(int $personKey, Permission $permission): array
    {
        return $this->real->listStoppedSources($personKey, $permission);
    }

    /**
     * As the real sources say.
     *
     * @param  string  $personColumn  The caller's column of the person's row key.
     * @param  string  $certificationColumn  The caller's column of the certification's row key.
     * @param  ?string  $day  The day asked about; null for today.
     */
    #[\Override]
    public function getCountingHoldingCondition(string $personColumn, string $certificationColumn, ?string $day = null): Builder
    {
        return $this->real->getCountingHoldingCondition($personColumn, $certificationColumn, $day);
    }

    /**
     * Delete the one certification, then answer as the real sources do.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  list<int>  $certificationKeys  The certifications' row keys.
     */
    #[\Override]
    public function getNeededStandings(array $personKeys, array $certificationKeys): array
    {
        $deleted = $this->deleted;
        DB::transaction(static function () use ($deleted): void {
            $deleted->retired_at = now()->toImmutable();
            $deleted->save();
        });

        return $this->real->getNeededStandings($personKeys, $certificationKeys);
    }

    /**
     * As the real sources say.
     *
     * @param  QueryException  $exception  What the statement threw.
     */
    #[\Override]
    public function isPendingMigration(QueryException $exception): bool
    {
        return $this->real->isPendingMigration($exception);
    }
}
