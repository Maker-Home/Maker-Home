<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Areas;

use App\Http\Resources\Areas\AreaRetirementPreview;
use App\Models\Areas\Area;
use App\Services\Places\AreaRetirementPreviews;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Read what retiring an area would move (docs/design.md ACC-29): the dialog that deletes an area reads it
 * to list what moves and to ask for the area that takes it only where one is needed. It says whether one
 * is needed, and for each type of record that would move how many, naming those the caller may read. A
 * retired area moves nothing. Nothing is written.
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
     * The preview.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Area  $areaId  The area the path named.
     */
    public function __invoke(Request $request, Area $areaId): AreaRetirementPreview
    {
        return $this->previews->of($areaId, Caller::of($request));
    }
}
