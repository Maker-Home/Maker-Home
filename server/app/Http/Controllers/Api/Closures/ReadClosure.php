<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Closures;

use App\Http\Resources\Closures\Closure;
use App\Models\Closures\Closure as ClosureRecord;
use App\Services\Closures\ClosureResources;
use Illuminate\Http\Request;

/**
 * Read one closure (EVT-27), as the list answers it.
 *
 * It names no sessions: the sessions of its period are read with the list of sessions over a span, and
 * each announcement it names is read with readAnnouncement.
 */
final readonly class ReadClosure
{
    /**
     * @param  ClosureResources  $resources  The answer.
     */
    public function __construct(private ClosureResources $resources) {}

    /**
     * The closure.
     *
     * @param  Request  $request  The call, which carries nothing.
     * @param  ClosureRecord  $closureId  The closure the path names.
     */
    public function __invoke(Request $request, ClosureRecord $closureId): Closure
    {
        return $this->resources->of([$closureId])[0];
    }
}
