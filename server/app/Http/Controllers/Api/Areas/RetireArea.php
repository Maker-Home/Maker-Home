<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Areas;

use App\Http\Resources\Areas\AccessArea;
use App\Models\Areas\Area as AreaRecord;
use App\Services\Areas\Areas;
use App\Services\Places\PlaceAnswers;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Retire an area (docs/design.md ACC-29): it is kept, since the access record names it, and read and
 * listed, and takes no change. An admin presses Retire on the Areas page. It is refused while hardware
 * that is not retired is located at it. An area retired already is answered as it is.
 */
final readonly class RetireArea
{
    /**
     * @param  Areas  $areas  The areas.
     * @param  PlaceAnswers  $answers  The area's answer.
     */
    public function __construct(
        private Areas $areas,
        private PlaceAnswers $answers,
    ) {}

    /**
     * Retire it.
     *
     * @param  Request  $request  The call, which carries the caller.
     * @param  AreaRecord  $areaId  The area the path named.
     * @return AccessArea|Refusal A refusal with code `stillInUse` while hardware is located at it.
     */
    public function __invoke(Request $request, AreaRecord $areaId): AccessArea|Refusal
    {
        $area = $this->areas->retire($areaId);

        return $area instanceof Refusal ? $area : $this->answers->area($area, Caller::of($request));
    }
}
