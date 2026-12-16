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
 * `GET /components/in-place/note`: the sample note's form, a form's own page (<x-modal-page>), which the
 * kit's parts that act in place open in the modal (ShowInPlaceParts). An empty note is refused in it,
 * with what was typed put back; a saved note closes the modal and the card of the page under it is
 * redrawn. It is served where the component page is, and nowhere else (routes/web/kit.php).
 */
final readonly class ShowInPlaceNote
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  Factory  $views  Blade.
     * @param  InPlaceSamples  $samples  The note as it stands.
     * @param  Session  $session  The refusal the last sending kept.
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

        return $this->views->make('kit.inPlaceNote', [
            'note' => $this->samples->note(),
            'refusal' => FormFaults::fromSession($this->session)->refusalFor(SendInPlaceSample::NOTE_FORM),
        ]);
    }
}
