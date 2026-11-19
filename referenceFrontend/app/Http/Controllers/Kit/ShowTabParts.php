<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kit;

use App\Support\Kit\ComponentSamples;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * `GET /components/tabs` and `GET /components/tabs/reading`: the kit's strip of tabs that switch in place
 * (<x-tabs>, <x-tab-panel>, public/assets/parts.js), in the member's layout, each tab a page of its own
 * under the same head: Overview; Reading, flagged, whose region holds a part that reads itself again;
 * one the person may not open, drawn disabled; and Components, which leads out of the strip to the
 * component page and so is a page. Each tab's page has its own title. It calls no API. It is served where
 * the component page is, and nowhere else (routes/web/kit.php).
 */
final readonly class ShowTabParts
{
    /** The route of the Overview tab. */
    public const string OVERVIEW = 'kit.tabs';

    /** The route of the Reading tab. */
    public const string READING = 'kit.tabs.reading';

    /** The seconds after which the Reading tab's part reads itself again. */
    public const int READ_AGAIN_SECONDS = 5;

    /**
     * @param  Factory  $views  Blade.
     * @param  UrlGenerator  $urls  The frontend's addresses.
     * @param  ComponentSamples  $clock  The kit's clock, for the time the reading part was read.
     */
    public function __construct(
        private Factory $views,
        private UrlGenerator $urls,
        private ComponentSamples $clock,
    ) {}

    /**
     * The page of the tab the address names.
     *
     * @param  Request  $request  The request, whose route names the tab.
     */
    public function __invoke(Request $request): View
    {
        return $this->views->make('kit.tabs', [
            'reading' => $request->routeIs(self::READING),
            'readAt' => $this->clock->today()->format('g:i:s a'),
            'components' => $this->urls->route('kit.components', ['face' => 'portal'], false),
        ]);
    }
}
