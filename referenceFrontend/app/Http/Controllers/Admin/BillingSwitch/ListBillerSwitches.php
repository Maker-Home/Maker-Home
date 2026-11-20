<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\BillingSwitch;

use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Money\OrganizationDays;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/billingSwitch`: the Billing switch page (docs/design.md MIG-14, MIG-16, MIG-17, ADM-1,
 * listBillerSwitches), its Memberships tab: each membership the source bills or once billed, how the
 * source renews it, the day it is paid through, whether a card is saved, when it was last refreshed,
 * whether it can be switched now and the server's own sentence for each reason it cannot, the day it was
 * switched, its first charge here, and any payment the source took after the switch. It is drawn from
 * what the list declares ({@see BillerSwitchList}): its address is read by the list's reader, and the API
 * is asked with that, paged by its cursor. An address the reader had to mend is answered with a redirect
 * to the address as mended before anything is read. A refusal is shown above the rows in the API's words.
 *
 * Each row offers Refresh ({@see RefreshSwitchMember}), and Switch or Hand back ({@see SetMembershipBiller})
 * by who bills it, each behind the kit's "are you sure", which says before it is pressed what follows in
 * the row's own figures. Each acts in place and redraws the list's results ({@see self::ROWS}). After a
 * refresh the row says so and offers Reload, which reads the list again. After a refusal the row's box is
 * drawn open, with the server's words and what was typed. Switch and Hand back are drawn disabled for a
 * person who may not switch billing, and Refresh for one who may not refresh people. A row's member links
 * to the membership's page, its first charge to the invoice and each payment the source took to the
 * payment, each for a person who may open that page, and is plain words for anyone else. It makes one call.
 */
final readonly class ListBillerSwitches
{
    /** The page's title, which the menu's entry also says. */
    public const string TITLE = 'Billing switch';

    /** The part every press of a row redraws: the list's results, which hold every row and the pager. */
    public const string ROWS = 'listResults';

    /** The flashed key that names the membership whose member a refresh was just started for. */
    public const string REFRESHING = 'billingSwitch.refreshing';

    /** The words of Switch and Hand back for a person who may not switch billing. */
    public const string NO_PERMISSION = 'Needs permission to switch billing';

    /**
     * @param  BillerSwitchList  $switches  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  CurrentPerson  $person  Who is calling, for what they may do and follow.
     * @param  RefusalsForPeople  $refusals  A refused list, as the page shows it.
     * @param  UrlGenerator  $urls  The addresses of the records a row links to.
     * @param  OrganizationDays  $days  The organization's today, against which a row's paid-through day is read.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private BillerSwitchList $switches,
        private ListRegistry $lists,
        private ListBars $bars,
        private CurrentPerson $person,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private OrganizationDays $days,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters, the order and the page's cursor.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $list = $this->lists->named(BillerSwitchList::ROUTE);
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all()));
        $asked = FormInput::query($request, ListDeclaration::VIEW);
        $view = $asked !== null && $this->bars->namesView($list, $asked) ? $asked : null;
        $mended = $this->bars->mended($list, $request->query->all(), $query, $view);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        $bar = $this->bars->bar($list, $query, $view);
        if ($bar->openView !== $view) {
            return new RedirectResponse($this->bars->address($list, $query, null), 303);
        }
        $rows = $this->switches->page($query);
        $refusal = $rows instanceof Refusal ? $this->refusals->forPerson($rows, 'listBillerSwitches') : null;
        $refreshing = $request->session()->get(self::REFRESHING);
        $filters = $query->withoutPage();
        $links = ['membership' => [], 'invoice' => [], 'payment' => []];
        if (! $rows instanceof Refusal) {
            $mayOpen = [
                'membership' => $this->person->holds(PermissionKey::MembersMembershipView),
                'invoice' => $this->person->holds(PermissionKey::MoneyInvoiceView),
                'payment' => $this->person->holds(PermissionKey::MoneyPaymentView),
            ];
            foreach ($rows->items as $row) {
                if ($mayOpen['membership']) {
                    $links['membership'][$row->membership->id] = $this->urls->route('admin.memberships.show', ['membershipId' => $row->membership->id]);
                }
                if ($mayOpen['invoice'] && $row->firstCharge !== null) {
                    $links['invoice'][$row->firstCharge->invoiceId] = $this->urls->route('admin.invoices.show', ['invoiceId' => $row->firstCharge->invoiceId]);
                }
                foreach ($mayOpen['payment'] ? $row->sourcePaymentsSinceSwitch : [] as $payment) {
                    $links['payment'][$payment->paymentId] = $this->urls->route('admin.payments.show', ['paymentId' => $payment->paymentId]);
                }
            }
        }

        return new Response($this->views->make('admin.billingSwitch.index', [
            'switches' => $rows instanceof Refusal ? null : $rows,
            'refusal' => $refusal,
            'bar' => $bar,
            'filtered' => $filters !== [],
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => $filters,
            'address' => $query->with([ListDeclaration::CURSOR => $query->get(ListDeclaration::CURSOR)]),
            'refreshing' => is_string($refreshing) ? $refreshing : null,
            'mayManage' => $this->person->holds(PermissionKey::MoneySwitchManage),
            'mayRefresh' => $this->person->holds(PermissionKey::MembersPersonRefresh),
            'links' => $links,
            'today' => $this->days->today(),
        ])->render(), $refusal === null ? 200 : AdminAnswers::statusOf($refusal));
    }
}
