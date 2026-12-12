<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\BillingSwitch;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Items\RecurringItemState;
use App\Http\Requests\BillingSwitch\SwitchRecurringItemBillerRequest;
use App\Http\Resources\RecurringItems\RecurringItem;
use App\Models\Items\RecurringItem as RecurringItemRecord;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\Items\RecurringItemReader;
use App\Services\Items\RecurringItemResources;
use App\Services\Items\RecurringItems;
use App\Services\Memberships\MembershipDays;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Term;
use App\Support\Memberships\MembershipDetails;
use App\Support\Refusal;
use Carbon\CarbonImmutable;

/**
 * Switch a storage holding the store billed to this system's billing (docs/design.md MIG-28, PAY-33,
 * SEC-59): the one step that moves who bills a tote or a pallet that came across by a count, so a unit
 * is never billed by both or by neither. The caller gives the last day the store is paid through now:
 * the days since the day the count recorded are kept as paid at the store, with nothing in the ledger,
 * and its first term here begins the day after, when the billing schedule bills it; nothing is charged
 * at the switch. The charge at the store is stopped by hand in the same sitting. Refused, changing
 * nothing: a day before the one the count recorded; a day whose grace has passed, where the holding
 * would stand expired, so its days are first brought up to date at the store or it is ended; a day more
 * than one term of its price after today, which the store never bills ahead; and a holding
 * that has ended, or whose unit was found empty. One billed here already is answered as it is, and
 * nothing is written. It takes no billing lock of the payer, as a membership's switch does: it only
 * hands a holding to this system ({@see RecurringItems::switchToHere()}). The answer is the holding, as reading it answers. An integration key given the
 * permission switches as an admin does, and the trail names the key.
 */
final readonly class SwitchRecurringItemBiller
{
    /** The words of the refusal of a holding that has ended. */
    private const string ENDED = 'You can\'t switch storage that has ended.';

    /** The words of the refusal of a day whose grace has passed. */
    private const string BEHIND = 'You can\'t switch storage that isn\'t paid up at the store. Bring it up to date at the store first, or end it.';

    /** The words of the refusal of a day more than a term ahead. */
    private const string AHEAD = 'The store bills a term at a time, so the day it is paid through can\'t be more than a term from today. Check the day and try again.';

    /** How a day is written in a refusal. */
    private const string DAY_WORDS = 'l, F j, Y';

    /**
     * @param  RecurringItems  $holdings  Makes the switch.
     * @param  RecurringItemReader  $reader  Where the holding stands.
     * @param  RecurringItemResources  $resources  The answer.
     * @param  MembershipDays  $days  Today, in the organization's days.
     * @param  ActedByCaller  $actors  Who switches: the caller's person, or an integration key.
     */
    public function __construct(
        private RecurringItems $holdings,
        private RecurringItemReader $reader,
        private RecurringItemResources $resources,
        private MembershipDays $days,
        private ActedByCaller $actors,
    ) {}

    /**
     * Switch it.
     *
     * @param  SwitchRecurringItemBillerRequest  $request  Who bills it from its next due day.
     * @param  RecurringItemRecord  $recurringItemId  The holding the path named.
     * @return RecurringItem|Refusal A refusal: `invalidArgument` naming `recurringItem` for a holding that has
     *                               ended or whose unit was found empty; `invalidArgument` naming `paidThrough`
     *                               for a day before the one the count recorded, one whose grace has passed,
     *                               or one more than a term after today.
     */
    public function __invoke(SwitchRecurringItemBillerRequest $request, RecurringItemRecord $recurringItemId): RecurringItem|Refusal
    {
        $caller = Caller::of($request);
        if ($this->actors->of($caller) === null) {
            return StandardRefusals::noCredential();
        }
        if ($recurringItemId->billed_by !== $request->billedBy()) {
            $view = $this->reader->view($recurringItemId);
            $today = $this->days->today();
            if ($view->stateOn($today) === RecurringItemState::Ended) {
                return new Refusal(RefusalCode::InvalidArgument, self::ENDED, 'A holding that has ended, or whose unit was found empty, is not switched.', ['recurringItem' => self::ENDED]);
            }
            $paidThrough = $request->paidThrough();
            $counted = $view->details->paidThrough;
            if ($counted !== null && $paidThrough < $counted) {
                $words = 'The day it is paid through can\'t be before '.CarbonImmutable::parse($counted)->format(self::DAY_WORDS).', the day it was counted as paid through.';

                return new Refusal(RefusalCode::InvalidArgument, $words, 'paidThrough is on or after the last paid day the count recorded.', ['paidThrough' => $words]);
            }
            if ($paidThrough > (new Term(new BillingDay($today), $view->term->recurringTerm(), $today))->nextBillingDay()) {
                return new Refusal(RefusalCode::InvalidArgument, self::AHEAD, 'paidThrough is no later than today and one term of the holding\'s price.', ['paidThrough' => self::AHEAD]);
            }
            if (MembershipDetails::addDays($paidThrough, $view->details->graceDays) < $today) {
                return new Refusal(RefusalCode::InvalidArgument, self::BEHIND, 'paidThrough with the item\'s grace before today would leave the holding expired.', ['paidThrough' => self::BEHIND]);
            }
            $this->holdings->switchToHere($recurringItemId, $paidThrough);
        }

        return $this->resources->holding($recurringItemId, $caller);
    }
}
