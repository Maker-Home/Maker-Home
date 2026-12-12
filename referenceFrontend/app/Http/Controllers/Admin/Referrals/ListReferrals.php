<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Referrals;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/referrals`: the referral program and every referral (docs/design.md REF-1 to REF-4, ADM-1,
 * `listReferrals`). Above the list stands the card Referral program, the settings that run it read together with
 * the bar's reads ({@see ReferralProgram}): whether referrals are offered and the reward a referral gives, with
 * Edit, which opens its form in a modal ({@see ShowReferralProgram}). The referrals are the newest
 * first, a page of the API's list at a time: the member who referred, the person who joined, each leading
 * to their page, the day joined, the status, why it earned no reward, the day it qualifies while it is
 * pending, and the reward it gave. It is drawn from what the list declares ({@see ReferralsList}): its address
 * is read by the list's reader, and the API is asked with that. Over the list stands the list's bar
 * ({@see ListBars}) with Status, Referrer and Referred person, sent by its Apply, then Clear all; a person's
 * page leads here with Referrer set. An address the reader had to mend is answered with a redirect to the
 * address as mended. A refusal of the list is the refused page.
 */
final readonly class ListReferrals
{
    /** The page's title. */
    public const string TITLE = 'Referrals';

    /** The card Referral program, a part of the page that its form's Save redraws. */
    public const string PROGRAM = 'referralProgram';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ReferralsList  $referrals  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  ReferralProgram  $program  The settings of the referral program.
     * @param  OrganizationTime  $organization  The organization's currency, which the credit is in.
     */
    public function __construct(
        private CurrentPerson $access,
        private ReferralsList $referrals,
        private ListRegistry $lists,
        private ListBars $bars,
        private AdminResponses $pages,
        private Factory $views,
        private ReferralProgram $program,
        private OrganizationTime $organization,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters and the page's cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $this->access->token();
        $list = $this->lists->named(ReferralsList::ROUTE, ReferralsList::OPERATION);
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all()));
        $asked = FormInput::query($request, ListDeclaration::VIEW);
        $view = $asked !== null && $this->bars->namesView($list, $asked) ? $asked : null;
        $mended = $this->bars->mended($list, $request->query->all(), $query, $view);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        // What the bar reads goes in the first round; the list itself once the address stands.
        $this->bars->ask($list, $query);
        $this->program->ask();
        $bar = $this->bars->bar($list, $query, $view);
        if ($bar->openView !== $view) {
            return new RedirectResponse($this->bars->address($list, $query, null), 303);
        }
        $referrals = $this->referrals->page($query);
        if ($referrals instanceof Refusal) {
            return $this->pages->refusedPage($referrals, 'listReferrals', self::TITLE);
        }
        $filters = $query->withoutPage();

        return new Response($this->views->make('admin.referrals.index', [
            'referrals' => $referrals,
            'bar' => $bar,
            'filtered' => $filters !== [],
            'kept' => $filters,
            'program' => $this->program->settings(),
            'currency' => $this->organization->currency(),
        ])->render());
    }
}
