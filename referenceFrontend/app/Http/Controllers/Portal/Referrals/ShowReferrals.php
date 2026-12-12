<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Referrals;

use App\ApiClient\ApiClient;
use App\ApiClient\Person;
use App\ApiClient\ReferralCode;
use App\ApiClient\ReferralList;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalResponses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\FormInput;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /portal/referrals`: the member's referrals (docs/design.md REF-1, REF-4, SEC-10), drawn from their
 * own record (`readPerson`). Where the record holds no referral code, "Get my link" makes it in place
 * ({@see GetReferralLink}); where it holds one, its link is read with `setReferralCode`, which answers a
 * code made before as it is and makes nothing, and drawn with Copy, or the code alone where the server
 * gives no link. Under it, how many are pending and how many rewarded, from the record, and the referrals
 * they made (`listPersonReferrals`), the newest first, a page at a time: the day each joined and its status.
 * The person referred is never drawn. The page says that referrals are for members in good standing. For a
 * person the read of who is calling does not give the permission for their own referrals (the built-in
 * `members.personReferral.mine.view`, which good standing gives), "Get my link" is
 * drawn disabled with the kit's sentence, and nothing else is read, so no referral is drawn. While the organization does not
 * offer referrals the page does not apply, and is the not-found page.
 */
final readonly class ShowReferrals
{
    /** The page's title. */
    public const string TITLE = 'Referrals';

    /** The name of the form "Get my link", for its refusal drawn in the card of the link. */
    public const string FORM = 'referralLink';

    /** The part "Get my link" redraws: the card of the link, with the refusal of the press in it. */
    public const string LINK = 'referralLink';

    /** The part a page of the referrals redraws: the card of the referrals, with its counts and its pager. */
    public const string LIST = 'referralsList';

    /** What the page says to a person who may not refer anyone. */
    public const string FOR_MEMBERS = 'Referrals are for members in good standing.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Who is signed in, and their own record.
     * @param  CurrentPerson  $caller  What the read of who is calling says they may do on their own record.
     * @param  OrganizationTime  $organization  Whether the organization offers referrals.
     * @param  PortalResponses  $responses  The page when the API refuses the record.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  Session  $session  What the last press left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private CurrentPerson $caller,
        private OrganizationTime $organization,
        private PortalResponses $responses,
        private RefusalsForPeople $refusals,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the cursor of the referrals' page.
     *
     * @throws NotFoundHttpException While the organization does not offer referrals.
     */
    public function __invoke(Request $request): Response
    {
        if ($this->organization->organization()?->referralsOn !== true) {
            throw new NotFoundHttpException;
        }
        $record = $this->person->record();
        if (! $record instanceof Person) {
            return $this->responses->refusedPage($record ?? PortalRefusals::unreadable(), 'readPerson', self::TITLE);
        }
        $refers = $this->caller->mayCallOnOwn('listPersonReferrals');
        $cursor = FormInput::query($request, 'cursor');
        $referrals = $refers ? $this->api->listPersonReferrals($record->id, null, $cursor, returnTotalSize: true) : null;
        $link = $record->referralCode !== null && $this->caller->mayCallOnOwn('setReferralCode') ? $this->api->setReferralCode($record->id) : null;

        return new Response($this->views->make('portal.referrals.show', [
            'mayGetLink' => $this->caller->mayCallOnOwn('setReferralCode'),
            'link' => $link instanceof ReferralCode ? $link : null,
            'linkRefused' => $link instanceof Refusal ? $this->refusals->forPerson($link, 'setReferralCode') : null,
            'counts' => $record->referrals,
            'referrals' => $referrals instanceof ReferralList ? $referrals : null,
            'referralsRefused' => $referrals instanceof Refusal ? $this->refusals->forPerson($referrals, 'listPersonReferrals') : null,
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }
}
