<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\AddHardwareRequest;
use App\ApiClient\AddHardwareRequestLocation;
use App\ApiClient\ApiClient;
use App\ApiClient\HardwareType;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\LocationChoice;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/hardware`: add a piece of hardware (`addHardware`, docs/design.md D38, R586), which asks
 * the person to confirm it is them each time. Its set-up code is shown on the page that answers this
 * request and on no other. The form sends a fresh idempotency key, so a second press adds nothing more.
 */
final readonly class AddHardware
{
    /** The form's name on its page. */
    public const string FORM = 'hardware';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the form, or on to the dialog that confirms it is you.
     * @param  AdminFeedback  $feedback  Where a refusal found before the API is asked is kept for the form.
     * @param  UrlGenerator  $urls  The form's own page.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * Add the piece and show its set-up code, once.
     *
     * @param  Request  $request  The form.
     */
    public function __invoke(Request $request): RedirectResponse|Response
    {
        $backTo = $this->urls->route('admin.hardware.new');
        $type = HardwareType::tryFrom(FormInput::text($request, 'type'));
        if ($type === null) {
            $this->feedback->refused(new ShownRefusal('malformed', 'Nothing was added: choose what type of hardware it is.', ['type' => 'Choose what type of hardware it is.']), self::FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($backTo, 303);
        }
        $location = LocationChoice::parse(FormInput::filled($request, 'location'));
        $areaId = FormInput::filled($request, 'areaId');
        $added = $this->api->addHardware(new AddHardwareRequest(
            FormInput::text($request, 'name'),
            $type,
            $location === null ? Omitted::Field : new AddHardwareRequestLocation($location->type, $location->id),
            $areaId ?? Omitted::Field,
        ), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($added instanceof Refusal) {
            return $this->outcome->refused($request, $added, 'addHardware', self::FORM, $backTo, []);
        }

        return new Response($this->views->make('admin.hardware.setUp', ['name' => $added->hardware->name, 'hardwareId' => $added->hardware->id, 'setUp' => $added->setUp, 'heading' => 'The hardware was added'])->render(), 201);
    }
}
