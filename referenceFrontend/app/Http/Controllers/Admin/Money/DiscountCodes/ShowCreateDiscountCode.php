<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\DiscountCodes;

use App\Services\Admin\AdminAnswers;
use App\Services\Admin\Money\OrganizationDays;
use App\Services\Admin\OrganizationTime;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/discountCodes/new`: the form that creates a discount code (docs/design.md PAY-17,
 * createDiscountCode), a form's own page that opens in a modal: the code, what it is, the type of line it
 * applies to, an amount or a share it takes off, typed in the organization's currency or as a percentage,
 * its uses in all and for each person, and its days. It says that what a code takes off never changes.
 */
final readonly class ShowCreateDiscountCode
{
    /** The form's name on its page. */
    public const string FORM = 'createDiscountCode';

    /**
     * @param  OrganizationTime  $organization  The currency amounts are typed in.
     * @param  OrganizationDays  $days  Today, the first day offered.
     * @param  AdminAnswers  $pages  The page where the organization's currency cannot be read.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private OrganizationTime $organization,
        private OrganizationDays $days,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $currency = $this->organization->currency();
        if ($currency instanceof ShownRefusal) {
            return $this->pages->shownRefusedPage($currency, 'Create a discount code');
        }

        return new Response($this->views->make('admin.money.discountCodes.create', [
            'currency' => $currency,
            'today' => $this->days->today(),
        ])->render());
    }
}
