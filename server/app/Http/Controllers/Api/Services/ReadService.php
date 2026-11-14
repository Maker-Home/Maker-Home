<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Services;

use App\Http\Resources\Services\Service;
use App\Models\Services\Service as ServiceRecord;
use App\Services\Services\ServiceAnswers;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read an extra service (docs/design.md SVC-1, SVC-2, SVC-3): the terms it is offered on and their
 * prices, who may take it, its grace, and for a service that hands out numbered units how many it has and
 * how many are free. Anyone may read a service that is offered now; one that is not is answered as an id
 * that names nothing. A caller who may manage services reads any service, with every term it is or was
 * offered on and the tax class its lines are set apart in.
 */
final readonly class ReadService
{
    /**
     * @param  ServiceAnswers  $answers  The answer, and whether the caller is answered whole.
     */
    public function __construct(private ServiceAnswers $answers) {}

    /**
     * The service.
     *
     * @param  Request  $request  The call, for who is calling.
     * @param  ServiceRecord  $serviceId  The service the path names.
     * @return Service|Refusal A refusal with code `notFound` for a service not offered, to a caller who may
     *                         not manage services.
     */
    public function __invoke(Request $request, ServiceRecord $serviceId): Service|Refusal
    {
        $whole = $this->answers->wholeFor(Caller::of($request));
        if (! $whole && ! $serviceId->offered) {
            return StandardRefusals::notFound();
        }

        return $this->answers->service($serviceId, $whole);
    }
}
