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
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\LocationChoice;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/hardware`: add a piece of hardware (`addHardware`, docs/design.md D38, R586), which asks
 * the person to confirm it is them where no recent confirmation stands. The answer is the piece alone: the
 * modal closes and the Hardware page's list is redrawn in place with the new row, which offers Set up to
 * make its key ({@see SetUpHardwareKey}). The form sends a fresh idempotency key, so a second press adds
 * nothing more. The types of credential it reads are sent only where the person changed the ticks from
 * those drawn to start ({@see STARTING_TICKS}), so a form left as drawn takes the server's own starting
 * list for its type; once changed, they are sent as ticked, none ticked included, and whether the list
 * will do is the server's to say ({@see ChangeHardware::ticked()}).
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
    public const array STARTING_TICKS = ['badge', 'classPass'];

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the form, or on to the dialog that confirms it is you.
     * @param  UrlGenerator  $urls  The form's own page and the Hardware page.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Add the piece.
     *
     * @param  Request  $request  The form.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $backTo = $this->urls->route('admin.hardware.new');
        $type = HardwareType::tryFrom(FormInput::text($request, 'type'));
        if ($type === null) {
            return $this->outcome->refusedShown($request, new ShownRefusal('malformed', 'Nothing was added: choose what type of hardware it is.', ['type' => 'Choose what type of hardware it is.']), self::FORM, $backTo);
        }
        $location = LocationChoice::parse(FormInput::filled($request, 'location'));
        $added = $this->api->addHardware(new AddHardwareRequest(
            FormInput::text($request, 'name'),
            $type,
            $location === null ? Omitted::Field : new AddHardwareRequestLocation($location->type, $location->id),
            self::changedTicks($request, $type),
        ), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($added instanceof Refusal) {
            return $this->outcome->refused($request, $added, 'addHardware', self::FORM, $backTo, []);
        }

        return $this->outcome->done($request, $this->urls->route('admin.hardware.index'), $added->name.' was added. Set it up to give it its key.');
    }

    /**
     * The types ticked, where they differ from those drawn to start that the type may read; left out where
     * they do not. A tick the type may not read is drawn disabled while it is chosen, and so is not sent: a
     * legacy reader's form left as drawn sends none, and takes its type's own starting list.
     *
     * @param  Request  $request  The form.
     * @param  HardwareType  $type  The type chosen.
     * @return list<AccessCredentialType>|Omitted
     */
    private static function changedTicks(Request $request, HardwareType $type): array|Omitted
    {
        $ticked = ChangeHardware::ticked($request);
        $values = array_map(static fn (AccessCredentialType $credential): string => $credential->value, $ticked);
        sort($values);
        $start = array_values(array_intersect(self::STARTING_TICKS, $type->credentialTypes()));
        sort($start);

        return $values === $start ? Omitted::Field : $ticked;
    }
}
