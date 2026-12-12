<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Invoices;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/invoices/new`: the form that raises an invoice by hand for one person
 * (docs/design.md PAY-19, D268, raiseInvoice): a fee or a materials fee, each line with its words and
 * amount before tax, the reason the payer reads, and the day it is due. The payer is told of it. Charging it to their saved card is
 * a second step, on the invoice's page. The API asks a recent reauthentication. It makes one call, the
 * person, whom it names; amounts are typed in the organization's currency, which the page's frame
 * already read. A modal shows it; it is a page of its own with script off.
 */
final readonly class ShowRaiseInvoice
{
    /** The form's name on its page. */
    public const string FORM = 'raiseInvoice';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  OrganizationTime  $time  The organization, whose currency amounts are typed in.
     * @param  IdempotencyKeys  $keys  The key the form carries.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private OrganizationTime $time,
        private IdempotencyKeys $keys,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request.
     * @param  string  $personId  The person who pays it, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $this->access->token();
        $person = $this->pool->readPerson($personId)->answer();
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', 'Create an invoice');
        }
        $currency = $this->time->currency();
        if ($currency instanceof ShownRefusal) {
            return $this->pages->shownRefusedPage($currency, 'Create an invoice');
        }

        return new Response($this->views->make('admin.money.invoices.raise', [
            'person' => $person,
            'currency' => $currency,
            'idempotencyKey' => $this->keys->forForm($request, self::FORM),
        ])->render());
    }
}
