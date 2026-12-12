<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\RecurringItems;

use App\Http\Resources\RecurringItems\RecurringItem;
use App\Models\Items\RecurringItem as RecurringItemRecord;
use App\Services\Items\RecurringItemResources;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Read a holding of an extra item (docs/design.md SVC-4, SVC-8, SVC-12): who holds it and who pays for
 * it, its unit, where it stands today, its last paid day and the next it falls due. It is its holder's
 * account: a holding the caller may not reach is refused, as an id that names nothing is (SEC-10).
 */
final readonly class ReadRecurringItem
{
    /**
     * @param  RecurringItemResources  $resources  The answer.
     */
    public function __construct(private RecurringItemResources $resources) {}

    /**
     * The holding.
     *
     * @param  Request  $request  The call, which carries the caller.
     * @param  RecurringItemRecord  $recurringItemId  The holding the path names.
     */
    public function __invoke(Request $request, RecurringItemRecord $recurringItemId): RecurringItem
    {
        return $this->resources->holding($recurringItemId, Caller::of($request));
    }
}
