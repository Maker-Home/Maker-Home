<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\BillingSwitch;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\Setting;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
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
 * `GET /admin/billing-switch`: the Billing switch page (MIG-14, MIG-16, MIG-17, ADM-1,
 * listBillerSwitches), its Memberships tab: each membership the source bills or once billed, how the
 * source renews it, the day it is paid through, whether a card is saved, when it was last refreshed,
 * whether it can be switched now and the server's own sentence for each reason it cannot, the day it was
 * switched, its first charge here, and any payment the source took after the switch. It is drawn from
 * what the list declares ({@see BillerSwitchList}): its address is read by the list's reader, and the API
 * is asked with that, paged by its cursor. An address the reader had to mend is answered with a redirect
 * to the address as mended before anything is read. A refusal is shown above the rows in the API's words.
 *
 * Each row offers Refresh ({@see RefreshSwitchMember}), and Switch or Hand back ({@see SwitchMembershipBiller})
 * by who bills it, each behind the kit's "are you sure", which says before it is pressed what follows in
 * the row's own figures. Each acts in place and redraws the list's results ({@see self::ROWS}). After a
 * refresh the row says so and offers Reload, which reads the list again. After a refusal the row's box is
 * drawn open, with the server's words and what was typed. Switch and Hand back are drawn disabled for a
 * person who may not switch billing, and Refresh for one who may not refresh people. A row's member links
 * to the membership's page, its first charge to the invoice and each payment the source took to the
 * payment, each for a person who may open that page, and is plain words for anyone else. A switched row
 * gives the reason its biller changed, an admin's or the automatic switch's.
 *
 * A line under the head says whether the automatic switch is on (MIG-16), read from its setting for a person
 * who may read settings, sent with the list's call; for anyone else it says they can't see it. The head
 * links to the setting's page, drawn disabled for a person who may not change settings.
 */
final readonly class ListBillerSwitches
{
    /** The page's title, which the menu's entry also says. */
    public const string TITLE = 'Billing switch';

    /** The part every press of a row redraws: the list's results, which hold every row and the pager. */
    public const string ROWS = 'listResults';

    /** The flashed key that names the membership whose member a refresh was just started for. */
    public const string REFRESHING = 'billingSwitchRefreshing';

    /** The setting that turns the automatic switch on (MIG-16). */
    public const string AUTOMATIC_SWITCH_SETTING = 'automaticSwitchEnabled';

    /** The words of Switch and Hand back for a person who may not switch billing. */
    public const string NO_PERMISSION = 'Needs permission to switch billing';

    /**
     * @param  BillerSwitchList  $switches  The list's calls to the API.
     * @param  ApiPool  $pool  The setting of the automatic switch, sent with the list's call.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  CurrentPerson  $person  Who is calling, for what they may do and follow.
     * @param  RefusalsForPeople  $refusals  A refused list, as the page shows it.
     * @param  UrlGenerator  $urls  The addresses of the records a row links to.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private BillerSwitchList $switches,
        private ApiPool $pool,
        private ListRegistry $lists,
        private ListBars $bars,
        private CurrentPerson $person,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters, the order and the page's cursor.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $this->person->token();
        $list = $this->lists->named(BillerSwitchList::ROUTE, BillerSwitchList::OPERATION);
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all()));
        $asked = FormInput::query($request, ListDeclaration::VIEW);
        $view = $asked !== null && $this->bars->namesView($list, $asked) ? $asked : null;
        $mended = $this->bars->mended($list, $request->query->all(), $query, $view);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        // What the bar reads goes in the first round; the list itself once the address stands.
        $this->bars->ask($list, $query);
        $bar = $this->bars->bar($list, $query, $view);
        if ($bar->openView !== $view) {
            return new RedirectResponse($this->bars->url($list, $query, null), 303);
        }
        $askedAutomatic = $this->person->mayCall('readSetting') ? $this->pool->readSetting(self::AUTOMATIC_SWITCH_SETTING) : null;
        $rows = $this->switches->page($query);
        $refusal = $rows instanceof Refusal ? $this->refusals->forPerson($rows, 'listBillerSwitches') : null;
        $refreshing = $request->session()->get(AdminFeedback::KEPT.'.'.self::REFRESHING)['membershipId'] ?? null;
        $filters = $query->withoutPage();
        $links = ['membership' => [], 'invoice' => [], 'payment' => []];
        if (! $rows instanceof Refusal) {
            $mayOpen = [
                'membership' => $this->person->mayCall('readMembership'),
                'invoice' => $this->person->mayCall('readInvoice'),
                'payment' => $this->person->mayCall('readPayment'),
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
            'links' => $links,
            'automaticSwitch' => self::automaticSwitchOn($askedAutomatic),
        ])->render(), $refusal === null ? 200 : AdminResponses::statusOf($refusal));
    }

    /**
     * Whether the automatic switch is on, asked only of a person who may read settings.
     *
     * @param  ?PendingCall<Setting>  $asked  The setting, asked; null for a person who may not read settings.
     * @return ?bool Null where it is not read, or its read is refused.
     */
    private static function automaticSwitchOn(?PendingCall $asked): ?bool
    {
        $setting = $asked?->answer();

        return $setting === null || $setting instanceof Refusal ? null : $setting->value === true;
    }
}
