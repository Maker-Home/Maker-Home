<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Areas;

use App\Contracts\People\PersonRecords;
use App\Http\Requests\Places\OutOfServiceMarkRequest;
use App\Http\Resources\Areas\AccessArea;
use App\Models\Areas\Area as AreaRecord;
use App\Services\Areas\Areas;
use App\Services\Places\PlaceAnswers;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Take an area out of service with a reason (docs/design.md ACC-12, R598): from now on every access
 * check from hardware located at it is refused with `outOfService`, and that hardware reads the reason
 * in its own state. Sent again, it replaces the reason and keeps when the mark was made. An admin presses
 * Take out of service on the Areas page or the area's page. A retired area takes no mark.
 */
final readonly class TakeAreaOutOfService
{
    /**
     * @param  Areas  $areas  The areas.
     * @param  PersonRecords  $people  The person who marks it.
     * @param  PlaceAnswers  $answers  The area's answer.
     */
    public function __construct(
        private Areas $areas,
        private PersonRecords $people,
        private PlaceAnswers $answers,
    ) {}

    /**
     * Mark it.
     *
     * @param  OutOfServiceMarkRequest  $request  The reason.
     * @param  AreaRecord  $areaId  The area the path named.
     * @return AccessArea|Refusal A refusal with code `notFound` for an area that is retired.
     */
    public function __invoke(OutOfServiceMarkRequest $request, AreaRecord $areaId): AccessArea|Refusal
    {
        $caller = Caller::of($request);
        $by = $caller->personId === null ? null : $this->people->find($caller->personId->value);
        $area = $this->areas->takeOutOfService($areaId, $request->reason(), $by);

        return $area instanceof Refusal ? $area : $this->answers->area($area, $caller);
    }
}
