<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Billing;

use App\ApiClient\ApiClient;
use App\ApiClient\InvoiceLineType;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\ApiClient\RenewalHoldReason;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/billing`: one payer's renewals (docs/design.md PAY-6, PAY-33, MIG-27,
 * R636, readAccount): their billing day and next charge, and each thing billed to them, with its term,
 * the last day paid for, the next day it falls due, and whether it is invoiced and paid by hand or
 * charged to the saved method. For a person who may run billing, a membership offers Bill by invoice
 * or Charge the saved method, each behind an "are you sure", and one whose renewal is on hold because
 * its last term was refunded or voided says so and offers Resume renewal, which asks a reauthentication.
 * It makes two calls, the person and the account, and one more for each membership among the things,
 * to read why its renewal is on hold; a membership the caller may not read is drawn without it.
 */
final readonly class ShowPayerBilling
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The form of a membership's row, as its refusal names it.
     *
     * @param  string  $membershipId  The membership's id.
     */
    public static function formFor(string $membershipId): string
    {
        return 'renewal'.$membershipId;
    }

    /**
     * The page.
     *
     * @param  string  $personId  The payer's id, from the path.
     */
    public function __invoke(string $personId): Response
    {
        $person = $this->api->readPerson($personId);
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', 'Billing');
        }
        $account = $this->api->readAccount($personId);
        if ($account instanceof Refusal) {
            return $this->pages->refusedPage($account, 'readAccount', 'Billing');
        }
        /** @var array<string, ?list<RenewalHoldReason|string>> $holds */
        $holds = [];
        foreach ($account->things as $thing) {
            if ($thing->type === InvoiceLineType::MembershipTerm && ! array_key_exists($thing->forId, $holds)) {
                $membership = $this->api->readMembership($thing->forId);
                $holds[$thing->forId] = $membership instanceof Refusal ? null : $membership->renewalHoldReasons;
            }
        }

        $may = [];
        foreach (PermissionKey::cases() as $permission) {
            $may[$permission->value] = $this->access->holds($permission);
        }

        return new Response($this->views->make('admin.money.billing.payer', [
            'person' => $person,
            'may' => $may,
            'account' => $account,
            'holds' => $holds,
            'mayRun' => $this->access->holds(PermissionKey::MoneyBillingRun),
        ])->render());
    }
}
