<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kit;

use App\Enums\KitSketch;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\ComponentSamples;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Response;

/**
 * One approved sketch drawn whole from the kit's parts, with placeholder words
 * (/components/sketches/visitorHome, visitorPanel, memberPanel, memberHome, badge): the visitor's home
 * with the headline block, the calendar and the cards beside it; the event's panel, for a visitor with
 * its two sides and for a member with one, each opened by its own address as the event's page is with
 * script off; the member's home with the badge button and the badge tile; and the badge page, its code a
 * placeholder. So the look can be photographed beside the sketch's pictures, and held by the browser
 * tests to the accessibility check, 360 pixels and the policy, before a screen is built on the parts.
 * Its sample buttons send nothing; the member's sign-in on the visitor's panel is the real one and comes
 * back here.
 * It is served where the component page is, and nowhere else (routes/web/kit.php).
 */
final readonly class ShowSketch
{
    /**
     * @param  Factory  $views  Blade.
     * @param  ComponentSamples  $samples  The sample words and the calendar's lines.
     * @param  UrlGenerator  $urls  The frontend's addresses.
     */
    public function __construct(
        private Factory $views,
        private ComponentSamples $samples,
        private UrlGenerator $urls,
    ) {}

    /**
     * The sketch's page.
     *
     * @param  string  $sketch  `visitorHome`, `visitorPanel`, `memberPanel`, `memberHome` or `badge` (App\Enums\KitSketch), as the route allows.
     */
    public function __invoke(string $sketch): View|Response
    {
        $currency = $this->samples->currency();
        if ($currency instanceof ShownRefusal) {
            return new Response($this->views->make('errors.5xx')->render(), Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $shown = KitSketch::from($sketch);
        $address = fn (KitSketch $page): string => $this->urls->route('kit.sketch', ['sketch' => $page->value], false);

        return $this->views->make('kit.sketch', [
            'sketch' => $shown,
            'today' => $this->samples->today(),
            'home' => $address(KitSketch::VisitorHome),
            'here' => $address($shown),
            'memberHome' => $address(KitSketch::MemberHome),
            'badgePage' => $address(KitSketch::Badge),
            'events' => $this->samples->sketchEvents($address(KitSketch::VisitorPanel), $address(KitSketch::MemberPanel), $currency),
            'nonmemberPrice' => $this->samples->amount(4000, $currency),
            'memberPrice' => $this->samples->amount(16000, $currency),
        ]);
    }
}
