<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Areas;

use App\Http\Resources\Areas\AreaRetirementPreview;
use App\Models\Areas\Area;
use App\Services\Places\AreaRetirementPreviews;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Read what retiring an area would move (ACC-29): whether an area to take it must be named, and for each
 * type of record that would move how many, naming those the caller may read. A retired area moves nothing.
 * Nothing is written.
 */
final readonly class PreviewAreaRetirement
{
    /**
     * @param  AreaRetirementPreviews  $previews  The answer.
     */
    public function __construct(
        private AreaRetirementPreviews $previews,
    ) {}

    /**
     * The preview; nothing is written.
     */
    public function __invoke(Request $request, Area $areaId): AreaRetirementPreview
    {
        return $this->previews->of($areaId, Caller::of($request));
    }
}
