<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\DiscountCodes;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\Money\OrganizationDays;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListBar;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/discountCodes/{discountCodeId}`: one discount code (docs/design.md PAY-17, ADM-1,
 * readDiscountCode), one page in two sections under its head, with its title and its status today. The
 * section Summary says what it takes off, of which type of line, for whom, its limits in all and for each
 * person, its days and its uses. The section Claims is every claim of the code, released ones included,
 * the newest first, a page of the API's list at a time, or only those of one order (listDiscountCodeClaims),
 * so a claim stranded by an order that never ended is found however old it is: the one list of the page,
 * drawn from what the list declares ({@see DiscountCodeClaimList}), whose route is this page, so the
 * list's bar over it (one form with Order, sent by its one Apply, then Clear all) and its pager under it
 * lead to this page's own address with the list's fields in its query. An address the list's reader had to
 * mend is answered with a redirect to the address as mended before anything is read. A refusal of the
 * claims is shown over their rows in the API's words.
 *
 * The head's main act is Edit, which opens the code's form in the modal, and More holds End now for a code
 * not ended; a claim that counts offers Release, which asks a reauthentication. Each is drawn disabled for
 * a person who may not manage codes. The code and the page of its claims are read together, in one round
 * with the organization whose day gives the status and whose time zone the bar's days are in
 * ({@see ApiPool}).
 */
final readonly class ShowDiscountCode
{
    /** The form that ends the code now, as its refusal names it. */
    public const string END_FORM = 'endDiscountCode';

    /** The form that releases a claim, as its refusal names it. */
    public const string RELEASE_FORM = 'releaseClaim';

    /** The parts Edit's save and End now redraw (public/assets/parts.js): the head first, then the summary. */
    public const string HEAD = 'codeHead codeSummary';

    /** The parts Release redraws: the list of the claims first, then the summary, whose uses it changes. */
    public const string CLAIMS = ListBar::RESULTS.' codeSummary';

    /**
     * @param  ApiPool  $pool  The page's reads sent together.
     * @param  OrganizationTime  $organization  The organization, read with them for today.
     * @param  OrganizationDays  $days  Today.
     * @param  DiscountCodeClaimList  $claims  The list's call to the API.
     * @param  ListRegistry  $lists  The registered lists, the claims' among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  RefusalsForPeople  $refusals  A refused list, as the page shows it.
     * @param  AdminAnswers  $pages  The page when the API refuses the code.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private OrganizationTime $organization,
        private OrganizationDays $days,
        private DiscountCodeClaimList $claims,
        private ListRegistry $lists,
        private ListBars $bars,
        private RefusalsForPeople $refusals,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the claims' `orderReference` and their page's cursor.
     * @param  string  $discountCodeId  The code's id, from the path.
     */
    public function __invoke(Request $request, string $discountCodeId): Response|RedirectResponse
    {
        $list = $this->lists->named(DiscountCodeClaimList::ROUTE);
        $code = [DiscountCodeClaimList::PARAMETER => $discountCodeId];
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all(), $code));
        $asked = FormInput::query($request, ListDeclaration::VIEW);
        $view = $asked !== null && $this->bars->namesView($list, $asked) ? $asked : null;
        $mended = $this->bars->mended($list, $request->query->all(), $query, $view);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        // The organization is read with the code and its claims, since the bar's days are in its time zone.
        $this->organization->ask();
        $codeAsked = $this->pool->readDiscountCode($discountCodeId);
        $claimsAsked = $this->claims->ask($discountCodeId, $query);
        $this->pool->send();
        $bar = $this->bars->bar($list, $query, $view);
        if ($bar->openView !== $view) {
            return new RedirectResponse($this->bars->address($list, $query, null), 303);
        }
        $read = $codeAsked->answer();
        if ($read instanceof Refusal) {
            return $this->pages->refusedPage($read, 'readDiscountCode', 'Discount code');
        }
        $claims = $claimsAsked->answer();

        return new Response($this->views->make('admin.money.discountCodes.show', [
            'code' => $read,
            'today' => $this->days->today(),
            'claims' => $claims instanceof Refusal ? $this->refusals->forPerson($claims, 'listDiscountCodeClaims') : $claims,
            'bar' => $bar,
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => [...$code, ...$query->withoutPage()],
        ])->render());
    }
}
