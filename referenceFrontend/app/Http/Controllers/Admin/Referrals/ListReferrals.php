<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Referrals;

use App\ApiClient\ApiClient;
use App\ApiClient\ReferralStatus;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/referrals`: every referral (docs/design.md REF-1 to REF-4, `listReferrals`), the newest
 * first, a page of the API's list at a time: the member who referred, the person who joined, each leading
 * to their page, the day joined, the status, why it earned no reward, the day it qualifies while it is
 * pending, and the reward it gave. Filtered by status, by chips that redraw the list in place, and by the
 * member who referred, as a person's page leads here; a status filter may give a page shorter than asked,
 * and its pager reads on. It makes one call.
 */
final readonly class ListReferrals
{
    /** The page's title. */
    public const string TITLE = 'Referrals';

    /** The query field of the status filter. */
    public const string STATUS = 'status';

    /** The query field of the referrer filter. */
    public const string REFERRER = 'referrerId';

    /** The part a filter or a page redraws: the chips of the status with the list under them. */
    public const string LIST = 'referralsList';

    /** The status chips, in order, each with its words; null for every referral. */
    private const array CHIPS = [['All', null], ['Pending', ReferralStatus::Pending], ['Rewarded', ReferralStatus::Rewarded], ['No reward', ReferralStatus::NoReward]];

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  UrlGenerator  $urls  The page's addresses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters and the page's cursor.
     */
    public function __invoke(Request $request): Response
    {
        $status = ReferralStatus::tryFrom(FormInput::query($request, self::STATUS) ?? '');
        $referrerId = FormInput::query($request, self::REFERRER);
        if ($referrerId !== null && preg_match('/^[A-Za-z0-9]{22}$/', $referrerId) !== 1) {
            $referrerId = null;
        }
        $cursor = FormInput::query($request, 'cursor');
        $referrals = $this->api->listReferrals($referrerId, null, $status?->value, $cursor, returnTotalSize: true);
        if ($referrals instanceof Refusal) {
            return $this->pages->refusedPage($referrals, 'listReferrals', self::TITLE);
        }

        return new Response($this->views->make('admin.referrals.index', [
            'referrals' => $referrals,
            'referrerId' => $referrerId,
            'chips' => $this->chips($status, $referrerId),
            'everyReferral' => $this->urls->route('admin.referrals', $status === null ? [] : [self::STATUS => $status->value]),
        ])->render());
    }

    /**
     * The chips that filter by status, All first, each keeping the referrer filter.
     *
     * @param  ?ReferralStatus  $status  The status filtered by; null for every referral.
     * @param  ?string  $referrerId  The member filtered by; null for every member.
     * @return list<array{label: string, href: string, current: bool}>
     */
    private function chips(?ReferralStatus $status, ?string $referrerId): array
    {
        $chips = [];
        foreach (self::CHIPS as [$label, $chip]) {
            $query = array_filter([self::REFERRER => $referrerId, self::STATUS => $chip?->value], static fn (?string $value): bool => $value !== null);
            $chips[] = ['label' => $label, 'href' => $this->urls->route('admin.referrals', $query), 'current' => $chip === $status];
        }

        return $chips;
    }
}
