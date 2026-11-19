<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\DiscountCodes;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Money\OrganizationDays;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/discountCodes/{discountCodeId}`: one discount code (docs/design.md PAY-17, readDiscountCode):
 * what it takes off, of which type of line, for whom, its limits in all and for each person, its days, its
 * uses and its status today; and its newest claims that stand, each with the payer, the order that holds
 * it and whether it counts as a use, leading to every claim of the code ({@see ListDiscountCodeClaims}).
 * It offers Edit, End now for a code not ended, and Release on a claim that counts, which asks a
 * reauthentication, each drawn disabled for a person who may not manage codes. It makes one call.
 */
final readonly class ShowDiscountCode
{
    /** The form that ends the code now, as its refusal names it. */
    public const string END_FORM = 'endDiscountCode';

    /** The form that releases a claim, as its refusal names it. */
    public const string RELEASE_FORM = 'releaseClaim';

    /** The parts Edit's save and End now redraw (public/assets/parts.js): the head first, then the summary. */
    public const string HEAD = 'codeHead codeSummary';

    /** The parts Release redraws on the code's page: its claims first, then the summary, whose uses it changes. */
    public const string CLAIMS = 'claimsList codeSummary';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  OrganizationDays  $days  Today.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private OrganizationDays $days,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $discountCodeId  The code's id, from the path.
     */
    public function __invoke(string $discountCodeId): Response
    {
        $code = $this->api->readDiscountCode($discountCodeId);
        if ($code instanceof Refusal) {
            return $this->pages->refusedPage($code, 'readDiscountCode', 'Discount code');
        }

        return new Response($this->views->make('admin.money.discountCodes.show', [
            'code' => $code,
            'today' => $this->days->today(),
            'mayManage' => $this->access->holds(PermissionKey::MoneyDiscountCodeManage),
        ])->render());
    }
}
