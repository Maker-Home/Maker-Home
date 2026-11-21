<?php

declare(strict_types=1);

namespace Tests\Support\Permissions;

use App\Contracts\Permissions\HeldCertificationSources;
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
final readonly class DeletedBetweenReads implements HeldCertificationSources
{
    /**
     * @param  HeldCertificationSources  $real  The real sources, asked for everything.
     * @param  Certification  $deleted  The certification deleted before the standings are read.
     */
    public function __construct(private HeldCertificationSources $real, private Certification $deleted) {}

    /**
     * As the real sources say.
     *
     * @param  int  $personKey  The person's row key.
     */
    #[\Override]
    public function countingHoldingsOf(int $personKey): ?Builder
    {
        return $this->real->countingHoldingsOf($personKey);
    }

    /**
     * As the real sources say.
     *
     * @param  int  $personKey  The holder's row key.
     * @param  array<int, int>  $holdings  The holding's row key to its certification's.
     */
    #[\Override]
    public function sources(int $personKey, array $holdings): array
    {
        return $this->real->sources($personKey, $holdings);
    }

    /**
     * As the real sources say.
     *
     * @param  int  $personKey  The person's row key.
     */
    #[\Override]
    public function of(int $personKey): array
    {
        return $this->real->of($personKey);
    }

    /**
     * As the real sources say.
     *
     * @param  Permission  $permission  The permission.
     */
    #[\Override]
    public function holdersOf(Permission $permission): array
    {
        return $this->real->holdersOf($permission);
    }

    /**
     * As the real sources say.
     *
     * @param  Certification  $certification  The certification.
     */
    #[\Override]
    public function givings(Certification $certification): array
    {
        return $this->real->givings($certification);
    }

    /**
     * As the real sources say.
     *
     * @param  list<int>  $holdingKeys  The holdings' row keys.
     */
    #[\Override]
    public function countingUntil(array $holdingKeys): array
    {
        return $this->real->countingUntil($holdingKeys);
    }

    /**
     * As the real sources say.
     *
     * @param  int  $personKey  The person's row key.
     * @param  Permission  $permission  The permission refused.
     */
    #[\Override]
    public function stoppedGiving(int $personKey, Permission $permission): array
    {
        return $this->real->stoppedGiving($personKey, $permission);
    }

    /**
     * As the real sources say.
     *
     * @param  string  $personColumn  The caller's column of the person's row key.
     * @param  string  $certificationColumn  The caller's column of the certification's row key.
     * @param  ?string  $day  The day asked about; null for today.
     */
    #[\Override]
    public function countingHoldingOf(string $personColumn, string $certificationColumn, ?string $day = null): Builder
    {
        return $this->real->countingHoldingOf($personColumn, $certificationColumn, $day);
    }

    /**
     * Delete the one certification, then answer as the real sources do.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  list<int>  $certificationKeys  The certifications' row keys.
     */
    #[\Override]
    public function neededStandings(array $personKeys, array $certificationKeys): array
    {
        $deleted = $this->deleted;
        DB::transaction(static function () use ($deleted): void {
            $deleted->retired_at = now()->toImmutable();
            $deleted->save();
        });

        return $this->real->neededStandings($personKeys, $certificationKeys);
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
