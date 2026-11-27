<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kit;

use App\Enums\PageArea;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\ComponentSamples;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Response;

/**
 * The component page drawn in the kit's own shell, in one area (/components/shell/public, member or
 * admin): the header with the brand, the menu with its groups, the switch and the account menu, all with
 * sample words, around the same parts the component page shows. So the shell can be seen, and held by the
 * browser tests to the accessibility check, 360 pixels and the policy, at every width and in every
 * area, without a sign-in and before any layout is built on it. It is served where the component page
 * is, and nowhere else (routes/web/kit.php).
 */
final readonly class ShowComponentShell
{
    /**
     * @param  Factory  $views  Blade.
     * @param  ComponentSamples  $samples  The sample words.
     * @param  UrlGenerator  $urls  The frontend's addresses.
     */
    public function __construct(
        private Factory $views,
        private ComponentSamples $samples,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page in one area's shell.
     *
     * @param  string  $area  `public`, `member` or `admin` (App\Enums\PageArea), as the route allows.
     */
    public function __invoke(string $area): View|Response
    {
        $currency = $this->samples->currency();
        if ($currency instanceof ShownRefusal) {
            return new Response($this->views->make('errors.5xx')->render(), Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return $this->views->make('kit.shell', [
            'area' => PageArea::from($area),
            'refusal' => $this->samples->refusal(),
            'today' => $this->samples->today(),
            'events' => $this->samples->events($this->urls->route('kit.shell', ['area' => $area], false)),
            'busyTimes' => $this->samples->busyTimes(),
            'items' => $this->samples->items($currency),
            'itemPicture' => $this->samples->itemPicture(),
        ]);
    }
}
