<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kit;

use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormFaults;
use App\Support\Kit\InPlaceSamples;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;

/**
 * `GET /components/in-place/guests`: the sample guests' sheet, which the kit's parts that act in place
 * open in the modal (ShowInPlaceParts): how many guests come, with Fewer and More, each a step that
 * keeps the sheet open and draws it again, and Done. A step past the edge is refused in the sheet. With
 * script off it is a page of its own, to which each step comes back. It is served where the component
 * page is, and nowhere else (routes/web/kit.php).
 */
final readonly class ShowInPlaceGuests
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  Factory  $views  Blade.
     * @param  InPlaceSamples  $samples  How many guests come.
     * @param  Session  $session  The refusal the last step kept.
     */
    public function __construct(
        private CurrentPerson $access,
        private Factory $views,
        private InPlaceSamples $samples,
        private Session $session,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): View
    {
        $this->access->token();

        return $this->views->make('kit.inPlaceGuests', [
            'guests' => $this->samples->guests(),
            'most' => InPlaceSamples::MOST_GUESTS,
            'refusal' => FormFaults::fromSession($this->session)->refusalFor(SendInPlaceSample::GUESTS_FORM),
        ]);
    }
}
