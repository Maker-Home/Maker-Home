<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\AccessCredentialType;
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
 * the person to confirm it is them where no recent confirmation stands. Its set-up code is shown on the page
 * that answers this request and on no other. The form sends a fresh idempotency key, so a second press adds
 * nothing more. The types of credential it reads are sent only where the person changed the ticks from
 * those drawn to start ({@see STARTING_TICKS}), so a form left as drawn takes the server's own starting
 * list for its type; once changed, they are sent as ticked, none ticked included, and whether the list
 * will do is the server's to say ({@see SetCredentialTypes::ticked()}).
 */
final readonly class AddHardware
{
    /** The form's name on its page. */
    public const string FORM = 'hardware';

    /**
     * The types of credential the form draws ticked to start: every type but the access card, as the
     * server starts a reader. The server answers no starting list the form could draw from.
     *
     * @var list<string>
     */
    public const array STARTING_TICKS = ['printedCode', 'badge', 'classPass'];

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
        $added = $this->api->addHardware(new AddHardwareRequest(
            FormInput::text($request, 'name'),
            $type,
            $location === null ? Omitted::Field : new AddHardwareRequestLocation($location->type, $location->id),
            self::changedTicks($request),
        ), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($added instanceof Refusal) {
            return $this->outcome->refused($request, $added, 'addHardware', self::FORM, $backTo, []);
        }

        return new Response($this->views->make('admin.hardware.setUp', ['name' => $added->hardware->name, 'hardwareId' => $added->hardware->id, 'setUp' => $added->setUp, 'heading' => 'The hardware was added'])->render(), 201);
    }

    /**
     * The types ticked, where they differ from those drawn to start; left out where they do not.
     *
     * @param  Request  $request  The form.
     * @return list<AccessCredentialType>|Omitted
     */
    private static function changedTicks(Request $request): array|Omitted
    {
        $ticked = SetCredentialTypes::ticked($request);
        $values = array_map(static fn (AccessCredentialType $type): string => $type->value, $ticked);
        sort($values);
        $start = self::STARTING_TICKS;
        sort($start);

        return $values === $start ? Omitted::Field : $ticked;
    }
}
