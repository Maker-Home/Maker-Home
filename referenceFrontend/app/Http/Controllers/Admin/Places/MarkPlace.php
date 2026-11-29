<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Places;

use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\Places;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\PlaceWords;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/tools/{toolId}/outOfService` and the same for an area: take it out of service with the
 * reason typed (docs/design.md ACC-12, R598), and go to its page. Every scan there is refused until it is
 * returned to service.
 */
final readonly class MarkPlace
{
    /** The form's name on its page. */
    public const string FORM = 'outOfService';

    /**
     * @param  Places  $places  The tools and areas.
     * @param  UrlGenerator  $urls  Its page and the form.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private Places $places,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `reason` and the tag it was drawn with.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $type = PlaceType::of($request);
        $placeId = PlaceType::requiredId($request);
        $routes = PlaceWords::routes($type);
        $backTo = $this->urls->route($routes.'outOfService', ['placeId' => $placeId, ...OpenedFrom::kept($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, Places::operation('takeOutOfService', $type), self::FORM, $backTo);
        }
        $marked = $this->places->takePlaceOutOfService($type, $placeId, FormInput::text($request, 'reason'), $etag);
        if ($marked instanceof Refusal) {
            return $this->outcome->refused($request, $marked, Places::operation('takeOutOfService', $type), self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route($routes.'show', ['placeId' => $placeId, ...OpenedFrom::kept($request)]), 'Out of service. Every scan there is refused until it is returned to service.');
    }
}
