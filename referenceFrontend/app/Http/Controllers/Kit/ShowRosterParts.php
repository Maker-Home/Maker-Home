<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kit;

use App\Support\Kit\ComponentSamples;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;

/**
 * `GET /components/roster`: the roster's parts, in the member's layout, with sample words: the scan
 * panel closed, open with a stand-in for the camera's view, and open under an answer in each of its
 * three tones; and the roster's row in each state, not checked in, with guests, with the waiver not
 * signed, checked in with its time, and completed. So the parts can be seen at a phone's width and a
 * desktop's, and held by the browser tests to the accessibility check, 360 pixels and the policy, before
 * a page is built on them. The panel's button opens nothing, and each row's forms send to this page's
 * own address, which keeps nothing and comes back here (SendRosterSample). It is served where the
 * component page is, and nowhere else (routes/web/kit.php).
 */
final readonly class ShowRosterParts
{
    /**
     * @param  Factory  $views  Blade.
     * @param  ComponentSamples  $samples  Now, in the organization's time zone.
     * @param  UrlGenerator  $urls  The frontend's addresses.
     */
    public function __construct(
        private Factory $views,
        private ComponentSamples $samples,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): View
    {
        return $this->views->make('kit.roster', [
            'arrived' => $this->samples->today()->modify('-25 minutes'),
            'send' => $this->urls->route('kit.roster.send', [], false),
            'components' => $this->urls->route('kit.components', ['face' => 'portal'], false),
        ]);
    }
}
