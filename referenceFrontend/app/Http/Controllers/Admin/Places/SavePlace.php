<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Places;

use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\Places;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\PlaceWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/tools`, `PATCH /admin/tools/{toolId}` and the same for areas: add a tool or an area, or
 * change one (docs/design.md ACC-29), from its form, and go back to the list. A shop or an area left at
 * None is sent as none. A refusal goes back to the form in the API's words, with what was typed.
 */
final readonly class SavePlace
{
    /** The form's name on its page. */
    public const string FORM = 'place';

    /**
     * @param  Places  $places  The tools and areas.
     * @param  UrlGenerator  $urls  The list and the form.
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
     * @param  Request  $request  The form: `name`, `shopId`, `areaId` or `outsideDoor`, and a new one's idempotency key.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $type = PlaceType::of($request);
        $placeId = PlaceType::id($request);
        $routes = PlaceWords::routes($type);
        $name = FormInput::text($request, 'name');
        $shopId = FormInput::filled($request, 'shopId');
        $areaId = FormInput::filled($request, 'areaId');
        $outsideDoor = FormInput::ticked($request, 'outsideDoor');
        $saved = $placeId === null
            ? $this->places->create($type, $name, $shopId, $areaId, $outsideDoor, FormInput::text($request, IdempotencyKeys::FIELD))
            : $this->places->change($type, $placeId, $name, $shopId, $areaId, $outsideDoor);
        if ($saved instanceof Refusal) {
            $backTo = $placeId === null ? $this->urls->route($routes.'new') : $this->urls->route($routes.'edit', ['placeId' => $placeId]);

            return $this->outcome->refused($request, $saved, Places::operation($placeId === null ? 'create' : 'change', $type), self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route($routes.'index'), $placeId === null ? PlaceWords::noun($type).' added.' : PlaceWords::noun($type).' saved.');
    }
}
