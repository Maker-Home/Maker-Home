<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\DiscountCodes;

use App\ApiClient\ApiPool;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Money\OrganizationDays;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\Steps;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/discount-codes/new`: a new discount code's page, which is its form (PAY-17,
 * D317, createDiscountCode), under the record head with Back alone to the list, "Back to Discount codes",
 * and Create where Save stands, drawn disabled with the kit's sentence for a person who may not make codes:
 * the code, what it is, the type of line it applies to, an amount or a share it takes off, typed in the
 * organization's currency or as a percentage, its uses in all and for each person, and its days. It says
 * that what a code takes off never changes. Drawn after a refusal of Create, it holds what was typed. The
 * form carries an idempotency key, the one it last sent where that sending's outcome is not known, so a
 * second press makes one code (API-4).
 */
final readonly class ShowCreateDiscountCode
{
    /** The form's name on its page. */
    public const string FORM = 'createDiscountCode';

    /** The id of the page's form, which the head's Create sends. */
    public const string FORM_ID = 'newCodeForm';

    /**
     * @param  ApiPool  $pool  The affiliation types a code may be limited to.
     * @param  OrganizationTime  $organization  The currency amounts are typed in.
     * @param  OrganizationDays  $days  Today, the first day offered.
     * @param  AdminResponses  $pages  The page where the organization's currency cannot be read.
     * @param  CurrentPerson  $access  Whether the person may make codes.
     * @param  UrlGenerator  $urls  The list, which Back leads to.
     * @param  Factory  $views  Blade.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     */
    public function __construct(
        private ApiPool $pool,
        private OrganizationTime $organization,
        private OrganizationDays $days,
        private AdminResponses $pages,
        private CurrentPerson $access,
        private UrlGenerator $urls,
        private Factory $views,
        private IdempotencyKeys $keys,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the form's last sending left.
     */
    public function __invoke(Request $request): Response
    {
        // The types are asked first, so they go with the organization's read.
        $types = EligibleAffiliationInput::ask($this->pool, $this->access);
        $currency = $this->organization->currency();
        if ($currency instanceof ShownRefusal) {
            return $this->pages->shownRefusedPage($currency, 'New discount code');
        }

        return new Response($this->views->make('admin.money.discountCodes.create', [
            'currency' => $currency,
            'today' => $this->days->today(),
            'affiliationTypes' => EligibleAffiliationInput::choices($types),
            'steps' => Steps::backAlone($this->urls->route(DiscountCodeList::ROUTE), ShowDiscountCode::BACK_TO),
            'saveWhyOff' => $this->access->mayCall('createDiscountCode') ? null : NoPermission::WORDS,
            'idempotencyKey' => $this->keys->forForm($request, self::FORM),
        ])->render());
    }
}
