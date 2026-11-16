<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Areas;

use App\Http\Resources\Areas\AccessArea;
use App\Models\Areas\Area as AreaRecord;
use App\Services\Places\PlaceAnswers;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Read an area (docs/design.md ACC-29, ACC-12): its facts, whether it is in service, and the hardware
 * located at it, each piece with its state and its demonstration, for a caller who may see hardware
 * there. An area's page reads it when it opens.
 */
final readonly class ReadArea
{
    /**
     * @param  PlaceAnswers  $answers  The area's answer.
     */
    public function __construct(private PlaceAnswers $answers) {}

    /**
     * The area.
     *
     * @param  Request  $request  The call, which carries the caller.
     * @param  AreaRecord  $areaId  The area the path named.
     */
    public function __invoke(Request $request, AreaRecord $areaId): AccessArea
    {
        return $this->answers->area($areaId, Caller::of($request));
    }
}
