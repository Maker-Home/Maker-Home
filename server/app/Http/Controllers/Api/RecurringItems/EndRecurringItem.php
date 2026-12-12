<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\RecurringItems;

use App\Http\Resources\RecurringItems\RecurringItem;
use App\Models\Items\RecurringItem as RecurringItemRecord;
use App\Services\Items\RecurringItemResources;
use App\Services\Items\RecurringItems;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * End a holding of an extra item (docs/design.md SVC-8): it renews no more and runs to the end of what
 * is paid, with nothing given back; its unit stays held until an admin finds it empty. A member ends their
 * own, and the person who pays for them theirs. A holding asked to end already, or ended, is answered as it
 * is, so a second press changes nothing.
 */
final readonly class EndRecurringItem
{
    /**
     * @param  RecurringItems  $holdings  Asks to end it.
     * @param  RecurringItemResources  $resources  The answer.
     */
    public function __construct(
        private RecurringItems $holdings,
        private RecurringItemResources $resources,
    ) {}

    /**
     * Ask to end it.
     *
     * @param  Request  $request  The call, which carries the caller.
     * @param  RecurringItemRecord  $recurringItemId  The holding the path names.
     */
    public function __invoke(Request $request, RecurringItemRecord $recurringItemId): RecurringItem
    {
        return $this->resources->holding($this->holdings->end($recurringItemId), Caller::of($request));
    }
}
