<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\RecurringItems;

use App\Http\Resources\RecurringItems\RecurringItem;
use App\Models\Items\RecurringItem as RecurringItemRecord;
use App\Services\Items\RecurringItemAnswers;
use App\Services\Items\RecurringItems;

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
     * @param  RecurringItemAnswers  $answers  The answer.
     */
    public function __construct(
        private RecurringItems $holdings,
        private RecurringItemAnswers $answers,
    ) {}

    /**
     * Ask to end it.
     *
     * @param  RecurringItemRecord  $recurringItemId  The holding the path names.
     */
    public function __invoke(RecurringItemRecord $recurringItemId): RecurringItem
    {
        return $this->answers->holding($this->holdings->end($recurringItemId));
    }
}
