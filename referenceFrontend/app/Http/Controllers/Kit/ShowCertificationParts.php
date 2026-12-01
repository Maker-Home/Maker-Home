<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kit;

use App\Services\Admin\CurrentPerson;
use App\Support\Kit\ComponentSamples;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;

/**
 * `GET /components/certifications`: a certification's card (<x-certification>), in the member's layout,
 * with sample words, in each state a person can stand in with one: current, current with no end, due
 * for renewal, expired, lapsed, revoked and not held, with and without a next class and the way it was
 * granted. Every day is counted from today, so the page shows each state on any day. So the card can be
 * seen at a phone's width and a desktop's, and held by the browser tests to the accessibility check, 360
 * pixels and the policy, before a page is built on it. Each Details button opens the kit's sample form
 * in the modal, as the kit has no class to open. It is served where the component page is, and nowhere else
 * (routes/web/kit.php).
 */
final readonly class ShowCertificationParts
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  Factory  $views  Blade.
     * @param  ComponentSamples  $samples  Now, in the organization's time zone.
     * @param  UrlGenerator  $urls  The frontend's addresses.
     */
    public function __construct(
        private CurrentPerson $access,
        private Factory $views,
        private ComponentSamples $samples,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): View
    {
        $this->access->token();
        $today = $this->samples->today()->setTime(0, 0);
        $day = static fn (int $days): string => $today->modify(($days < 0 ? '' : '+').$days.' days')->format('Y-m-d');
        $components = $this->urls->route('kit.components', ['face' => 'portal'], false);

        return $this->views->make('kit.certifications', [
            'days' => [
                'inAYear' => $day(330),
                'grantedAgo' => $day(-35),
                'soon' => $day(24),
                'grantedLongAgo' => $day(-341),
                'endedAgo' => $day(-20),
                'renewBy' => $day(70),
                'lapsedAgo' => $day(-400),
            ],
            'nextClass' => $today->modify('+9 days')->setTime(18, 30),
            'revokedAt' => $this->samples->today()->modify('-3 days'),
            'details' => $this->urls->route('kit.modal', [], false),
            'components' => $components,
        ]);
    }
}
