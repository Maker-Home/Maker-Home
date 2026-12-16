<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Contracts\PathRecordResolver;
use App\Models\Reports\SavedView;
use App\Support\PublicId;

/**
 * Resolves `savedViewId` in a path (docs/design.md REP-3): a saved view, by its id, with whom it may be
 * shared set on it: those who may open its report's list. Whether the caller reaches it is the permission
 * function's to answer: only the person whose view it is does, and one it is shared with is refused the
 * permission to change it.
 */
final readonly class SavedViewPathResolver implements PathRecordResolver
{
    /**
     * @param  SavedViews  $views  The saved views.
     */
    public function __construct(private SavedViews $views) {}

    /**
     * The view an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?SavedView
    {
        return PublicId::isWellFormed($value) ? $this->views->findShared($value) : null;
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
