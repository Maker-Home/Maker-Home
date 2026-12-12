<?php

declare(strict_types=1);

namespace App\Services\NoShows;

use App\Contracts\PathRecordResolver;
use App\Models\NoShows\NoShowAppeal;

/**
 * Resolves `noShowAppealId` in a path to its appeal of a no-show (docs/design.md SEC-10): one the caller
 * may not reach, its person's name among it, is then answered as one that names nothing, and every appeal
 * is, while the migration of the appeals is pending.
 */
final readonly class NoShowAppealPathResolver implements PathRecordResolver
{
    /**
     * @param  NoShowAppealsTable  $table  Whether the appeals' records are there yet.
     */
    public function __construct(private NoShowAppealsTable $table) {}

    /**
     * The appeal an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?NoShowAppeal
    {
        return $this->table->isThere() ? NoShowAppeal::query()->where('public_id', $value)->first() : null;
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
