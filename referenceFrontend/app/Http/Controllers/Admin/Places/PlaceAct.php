<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Places;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\Places;
use App\Support\Admin\PlaceWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/tools/{toolId}/outOfService` and `DELETE /admin/tools/{toolId}`, and the same for areas:
 * return it to service, or retire it (docs/design.md ACC-12, ACC-29), each sent from its "are you sure"
 * box, and go back to where it was pressed. The route says which by its default `act`. A refusal, such as
 * hardware still located there, is shown in the API's words inside the part the press redraws: the list,
 * or all under the page's head. A press from the list comes back to the list
 * (App\Http\Middleware\BackToPlaces).
 */
final readonly class PlaceAct
{
    /** The name a refusal of either act carries, which the list and the page draw inside the part the act redraws. */
    public const string FORM = 'placeAct';

    /**
     * @param  Places  $places  The tools and areas.
     * @param  UrlGenerator  $urls  The page to go back to.
     * @param  AdminAnswers  $answers  Where the browser goes next.
     * @param  FormOutcome  $outcome  Back to the page with a refusal, named for the part it is drawn in.
     */
    public function __construct(
        private Places $places,
        private UrlGenerator $urls,
        private AdminAnswers $answers,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The box's form.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $type = PlaceType::of($request);
        $placeId = PlaceType::requiredId($request);
        $routes = PlaceWords::routes($type);
        $retiring = $request->route('act') === 'retire';
        $done = $retiring ? $this->places->retire($type, $placeId) : $this->places->returnToService($type, $placeId);
        if ($done instanceof Refusal) {
            return $this->outcome->refused($request, $done, Places::operation($retiring ? 'retire' : 'returnToService', $type), self::FORM,
                $this->urls->route($retiring ? $routes.'index' : $routes.'show', $retiring ? [] : ['placeId' => $placeId]), [($type->value).'Id' => $placeId]);
        }

        return $retiring
            ? $this->answers->done($this->urls->route($routes.'index'), PlaceWords::noun($type).' deleted. It is kept in the history and can no longer be used.')
            : $this->answers->done($this->urls->route($routes.'show', ['placeId' => $placeId]), 'Back in service. Scans there are checked as usual.');
    }
}
