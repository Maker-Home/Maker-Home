<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Household;

use App\ApiClient\ApiPool;
use App\ApiClient\BillingAccountSummary;
use App\ApiClient\Household;
use App\ApiClient\Membership;
use App\ApiClient\Person;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalResponses;
use App\Support\Portal\PortalRefusals;
use App\Support\Portal\StatusWords;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /portal/household`: the family account (docs/design.md MEM-2, PRM-15, D142, D187), drawn from the
 * signed-in person's own record (`readPerson`), which names their household: its plan, who pays and the
 * people on it. The payer's account is then asked for (`readAccount`). Where the API answers it, the caller
 * is an adult on the account, the payer or another: the page adds the household's standing and last paid
 * day, from the household's membership that the person's own record carries, what is owed and the next
 * charge, and each name leads to that person's page ({@see ShowHouseholdPerson}). Where the API refuses
 * the account at the records, or answers that there is none, as it does a person under 18 or one with no
 * date of birth on record, the page shows the three facts and the names alone: it decides nothing the API did not. Any
 * other refusal is shown where the account's facts would stand. A person on no family account is told so.
 */
final readonly class ShowHousehold
{
    /** The page's title. */
    public const string TITLE = 'Family account';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalPerson  $person  Who is signed in, and their own record.
     * @param  PortalResponses  $responses  The page when the API refuses the record.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private PortalPerson $person,
        private PortalResponses $responses,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $record = $this->person->record();
        if (! $record instanceof Person) {
            return $this->responses->refusedPage($record ?? PortalRefusals::unreadable(), 'readPerson', self::TITLE);
        }
        $household = $record->household;
        $account = $household === null ? null : $this->pool->readAccount($household->payer->id)->answer();
        $adult = $household !== null && $account instanceof BillingAccountSummary;

        return new Response($this->views->make('portal.household.show', [
            'household' => $household,
            'account' => $adult ? $account : null,
            'accountRefused' => $account instanceof Refusal && ! in_array($account->error->code, [RefusalCode::NotFound->value, RefusalCode::PermissionMissing->value], true) ? $this->refusals->forPerson($account, 'readAccount') : null,
            'membership' => $adult ? self::membershipOf($record, $household) : null,
        ])->render());
    }

    /**
     * The household's membership as the person's own record carries it, told as a standing is told: the
     * newest of those that cover the household and have not ended.
     *
     * @param  Person  $record  The signed-in person's own record.
     * @param  Household  $household  Their household.
     */
    private static function membershipOf(Person $record, Household $household): ?Membership
    {
        return StatusWords::told(array_values(array_filter(
            $record->memberships ?? [],
            static fn (Membership $membership): bool => $membership->householdId === $household->id,
        )));
    }
}
