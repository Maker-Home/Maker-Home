<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\DiscountCodes;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Money\OrganizationDays;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListAddress;
use App\Support\Admin\Lists\ListBar;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\RecordTags;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/discountCodes/{discountCodeId}`: one discount code's page, which is its form (docs/design.md
 * PAY-17, ADM-1, D317, readDiscountCode), under its head, in two sections: Details, the form, and Claims,
 * after it. Opened from the list of codes, its head steps through that list ({@see Stepping}, with
 * readDiscountCodeNeighbors asked in the round after the code is given) and Back leads to the list as it
 * was paged; opened from another page of the admin screens, Back alone leads there ({@see OpenedFrom});
 * opened any other way, Back alone leads to the list, "Back to Discount codes". Every link and form of the
 * page that comes back to it carries where it was opened from ({@see self::fromList()}), so a press keeps its
 * stepping and its way back.
 *
 * Details holds the code's own fields, open and filled in, which the head's Save sends
 * ({@see ChangeDiscountCode}): its description, its uses in all and for each person, and its first and last
 * day. Beside them, as text, what never changes or is set elsewhere: what it takes off, of which type of
 * line, for whom, how many times it is used, in a part of its own that holds no field ({@see self::USES}),
 * and when it was ended. For a person who may not change codes every field and Save are drawn disabled
 * with the kit's sentence. The head's status is the code's today; More holds End now for a code not ended,
 * behind its "are you sure", drawn disabled with the kit's sentence for a person who may not change codes.
 *
 * Claims is every claim of the code, released ones included, the newest first, a page of the API's list at
 * a time, or only those of one order (listDiscountCodeClaims), so a claim stranded by an order that never
 * ended is found however old it is: the one list of the page, drawn from what the list declares
 * ({@see DiscountCodeClaimList}), whose route is this page, so the list's bar over it (one form with Order,
 * sent by its one Apply, then Clear all) and its pager under it lead to this page's own address with the
 * list's fields in its query. An address the list's reader had to mend is answered with a redirect to the
 * address as mended before anything is read, the list the page was opened from kept. A refusal of the
 * claims is shown over their rows in the API's words. A claim that counts offers Release, which asks a
 * reauthentication; it is a record of its own, and its press redraws the list, the head and the uses
 * ({@see self::CLAIMS}), never the form: a claim released does not move the code's version tag, so the
 * form stays as typed and its next Save is not refused for it.
 *
 * The page reads the organization, whose day gives the status and whose time zone the bar's days are in,
 * the code and the page of its claims in one round ({@see ApiPool}), then the list's neighbors where the
 * address carries the list. Drawn after a refusal of Save, the form holds what was typed and the tag it was
 * sent with.
 */
final readonly class ShowDiscountCode
{
    /** The id of the page's form, which the head's Save sends. */
    public const string FORM_ID = 'codeForm';

    /** The form's name, as its refusal names it. */
    public const string FORM = 'changeDiscountCode';

    /** The form that ends the code now, as its refusal names it. */
    public const string END_FORM = 'endDiscountCode';

    /** The form that releases a claim, as its refusal names it. */
    public const string RELEASE_FORM = 'releaseClaim';

    /** The part that holds the form. */
    public const string FORM_PART = 'codeDetails';

    /** The part that says how many times the code is used, which holds no field. */
    public const string USES = 'codeUses';

    /**
     * The parts Save, Discard and End now redraw (public/assets/parts.js): the head, whose status and End now
     * they change, and the part that holds the form, so the form is drawn again from the code as it stands
     * with its new version tag; where it holds changes not saved, the page asks first.
     */
    public const string DETAILS = 'codeHead '.self::FORM_PART;

    /** The parts Release redraws: the list of the claims, the head, whose status the uses give, and the uses. Never the form. */
    public const string CLAIMS = ListBar::RESULTS.' codeHead '.self::USES;

    /** What Back says where the page was not opened from the list. */
    public const string BACK_TO = 'Discount codes';

    /**
     * @param  ApiPool  $pool  The page's reads sent together.
     * @param  OrganizationTime  $organization  The organization, read with them for today.
     * @param  OrganizationDays  $days  Today.
     * @param  DiscountCodeClaimList  $claims  The list's call to the API.
     * @param  ListRegistry  $lists  The registered lists, the claims' among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  RefusalsForPeople  $refusals  A refused list, as the page shows it.
     * @param  AdminResponses  $pages  The page when the API refuses the code.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  CurrentPerson  $access  Whether the person may change codes.
     * @param  UrlGenerator  $urls  The list, which Back leads to.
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
        private AdminResponses $pages,
        private Stepping $stepping,
        private CurrentPerson $access,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * Where a code's page was opened from, as its address carries it ({@see OpenedFrom::kept()}), so a page a press
     * of it comes back to keeps its way back and its stepping: each link and form of the page carries it,
     * and each press's answer leads back with it.
     *
     * @param  Request  $request  The page's or the form's request.
     * @return array<string, string> The list's address or the other page's, where given.
     */
    public static function fromList(Request $request): array
    {
        return OpenedFrom::kept($request);
    }

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the claims' `orderReference` and their page's cursor, the list's address, and what the last sending of the form left.
     * @param  string  $discountCodeId  The code's id, from the path.
     */
    public function __invoke(Request $request, string $discountCodeId): Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $this->access->token();
        $fromList = self::fromList($request);
        // The list the page was opened from is the page's, not the claims': the claims' reader never sees it.
        $asked = array_diff_key($request->query->all(), [ListAddress::FIELD => true]);
        $list = $this->lists->named(DiscountCodeClaimList::ROUTE, DiscountCodeClaimList::OPERATION);
        $code = [DiscountCodeClaimList::PARAMETER => $discountCodeId];
        $query = $this->bars->shownOnly($list, ListReader::read($list, $asked, $code));
        $openView = FormInput::query($request, ListDeclaration::VIEW);
        $view = $openView !== null && $this->bars->namesView($list, $openView) ? $openView : null;
        $mended = $this->bars->mended($list, $asked, $query, $view);
        if ($mended !== null) {
            return new RedirectResponse(self::withList($mended, $fromList), 303);
        }
        // The organization is read with the code and its claims, since the bar's days are in its time zone.
        $this->organization->ask();
        $codeAsked = $this->pool->readDiscountCode($discountCodeId);
        $typesAsked = EligibleAffiliationInput::ask($this->pool, $this->access);
        $claimsAsked = $this->claims->ask($discountCodeId, $query);
        $this->pool->send();
        $bar = $this->bars->bar($list, $query, $view);
        if ($bar->openView !== $view) {
            return new RedirectResponse(self::withList($this->bars->address($list, $query, null), $fromList), 303);
        }
        $read = $codeAsked->answer();
        if ($read instanceof Refusal) {
            return $this->pages->refusedPage($read, 'readDiscountCode', 'Discount code');
        }
        // The neighbors are read once the code is given.
        $steps = $this->stepping->ask($request, DiscountCodeList::ROUTE, DiscountCodeList::OPERATION, $discountCodeId, 'admin.discountCodes.show', 'discountCodeId');
        if ($steps !== null) {
            $this->pool->send();
        }
        $claims = $claimsAsked->answer();

        return new Response($this->views->make('admin.money.discountCodes.show', [
            'code' => $read,
            'today' => $this->days->today(),
            'affiliationTypes' => EligibleAffiliationInput::choices($typesAsked),
            'claims' => $claims instanceof Refusal ? $this->refusals->forPerson($claims, 'listDiscountCodeClaims') : $claims,
            'bar' => $bar,
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => [...$code, ...$query->withoutPage(), ...$fromList],
            'steps' => $this->stepping->drawn($steps) ?? OpenedFrom::backAlone($request, $this->urls->route(DiscountCodeList::ROUTE), self::BACK_TO),
            'fromList' => $fromList,
            'etag' => RecordTags::forForm($request, self::FORM, $read->etag),
            'saveWhyOff' => $this->access->mayCall('changeDiscountCode') ? null : NoPermission::WORDS,
        ])->render());
    }

    /**
     * An address of this page with the list it was opened from kept in its query.
     *
     * @param  string  $address  The address.
     * @param  array<string, string>  $fromList  The list's address, where given ({@see self::fromList()}).
     */
    private static function withList(string $address, array $fromList): string
    {
        return $fromList === [] ? $address : $address.(str_contains($address, '?') ? '&' : '?').http_build_query($fromList);
    }
}
