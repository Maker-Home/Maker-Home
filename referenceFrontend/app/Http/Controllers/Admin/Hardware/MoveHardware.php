<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\SetHardwareLocationRequest;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\LocationChoice;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/hardware/{hardwareId}/location`: move a piece of hardware to the tool or area chosen, or to
 * nowhere (docs/design.md HW-5), and go back to the Hardware page. Its key is not touched. Moving asks a
 * recent reauthentication: where the API asks for one, the person confirms it is them and the move is sent again.
 */
final readonly class MoveHardware
{
    /** The form's name on its page. */
    public const string FORM = 'move';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The Hardware page and the form.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `location` and the tag it was drawn with.
     * @param  string  $hardwareId  The piece's id, from the path.
     */
    public function __invoke(Request $request, string $hardwareId): RedirectResponse
    {
        $choice = LocationChoice::parse(FormInput::filled($request, 'location'));
        $operation = $choice === null ? 'clearHardwareLocation' : 'setHardwareLocation';
        $backTo = $this->urls->route('admin.hardware.move', ['hardwareId' => $hardwareId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, $operation, self::FORM, $backTo);
        }
        $moved = $choice === null
            ? $this->api->clearHardwareLocation($hardwareId, $etag)
            : $this->api->setHardwareLocation($hardwareId, new SetHardwareLocationRequest($choice->type, $choice->id), $etag);
        if ($moved instanceof Refusal) {
            return $this->outcome->refused($request, $moved, $operation, self::FORM, $backTo, ['hardwareId' => $hardwareId]);
        }

        return $this->outcome->done($request, $this->urls->route('admin.hardware.index'), $choice === null ? 'Moved. It is located nowhere now.' : 'Moved. Its key was not changed.');
    }
}
