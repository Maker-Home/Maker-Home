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
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\HardwareSettingFields;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\LocationChoice;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/**
 * `POST /admin/hardware`: Create on a new piece of hardware's page, which adds the piece and goes on to its
 * page (HW-1, HW-2, HW-9, HW-17, ADM-1).
 *
 * The form carries a fresh idempotency key, so a second press adds nothing more. The types of credential the
 * piece reads are sent only where the person changed the ticks from those drawn to start, so a form left as
 * drawn takes the server's own starting list for its type. Once the piece is made, its screen is set where one
 * was typed and its type's settings where any differs from the default its type states, each with the version
 * tag the call before answered; a refusal of either leaves the piece made, and its page shows the first
 * refusal with what was typed. A moment typed that is not one is refused before anything is made. With script
 * off, Show this type's screen and settings saves nothing and draws the page again for the type chosen, with
 * what was typed but a secret.
 */
final readonly class AddHardware
{
    /** The form's name on its page. */
    public const string FORM = 'hardware';

    /** The button that, with script off, draws the page again for the type chosen, saving nothing. */
    public const string SHOW_TYPE = 'showType';

    /**
     * The types of credential the form draws ticked to start: every type but the access card, as the
     * server starts a reader. The server answers no starting list the form could draw from.
     *
     * @var list<string>
     */
    public const array STARTING_TICKS = ['badge', 'sessionPass'];

    /**
     * @param  FormOutcome  $outcome  Back to the form, or on to the dialog that confirms it is you.
     * @param  UrlGenerator  $urls  The form's own page and the new piece's.
     * @param  CurrentPerson  $access  Whether the person may set its screen and its settings.
     * @param  OrganizationTime  $moments  The organization's time zone, which a moment of a setting is typed in.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private CurrentPerson $access,
        private OrganizationTime $moments,
    ) {}

    /**
     * Add the piece.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $backTo = $this->urls->route('admin.hardware.new');
        if ($request->request->has(self::SHOW_TYPE)) {
            return $this->outcome->shownAgain($request, self::FORM, $backTo, self::typedBut($request));
        }
        $type = HardwareType::tryFrom(FormInput::text($request, 'type'));
        if ($type === null) {
            return $this->outcome->refusedShown($request, new ShownRefusal('invalidArgument', 'Nothing was added: choose what type of hardware it is.', ['type' => 'Choose what type of hardware it is.']), self::FORM, $backTo);
        }
        // A form that drew no Screen sends nothing of it, never read as one cleared.
        $screen = $this->access->knownNotPermitted('setHardwareScreen') || ! $request->request->has(ChangeHardware::DRAWN_SCREEN) ? null : ChangeHardware::screenToSet($request);
        $settings = $this->access->knownNotPermitted('setHardwareSettings') ? null : HardwareSettingFields::toSet($request, $this->moments);
        if ($settings instanceof ShownRefusal) {
            return $this->outcome->refusedShown($request, $settings, self::FORM, $backTo);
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

        $page = $this->urls->route('admin.hardware.show', ['hardwareId' => $added->id]);
        $etag = $added->etag;
        $first = null;
        if ($screen !== null) {
            $set = $this->api->setHardwareScreen($added->id, $screen, $etag);
            if ($set instanceof Refusal) {
                $first = [$set, 'setHardwareScreen'];
            } else {
                $etag = $set->etag;
            }
        }
        if ($settings !== null) {
            $set = $this->api->setHardwareSettings($added->id, $settings, $etag);
            if ($set instanceof Refusal) {
                $first ??= [$set, 'setHardwareSettings'];
            }
        }
        if ($first !== null) {
            // The piece stands: its page shows the refusal with what was typed, the key it was made with left behind.
            return $this->outcome->refused($request, $first[0], $first[1], ChangeHardware::FORM, $page, notKept: [IdempotencyKeys::FIELD]);
        }

        return $this->outcome->to($page);
    }

    /**
     * What the form sent, to draw it again for another type: all but the session's token, the button and
     * every secret setting typed, which is never kept.
     *
     * @return array<string, mixed>
     */
    private static function typedBut(Request $request): array
    {
        $secrets = [self::SHOW_TYPE];
        foreach (HardwareType::cases() as $type) {
            foreach (HardwareSettingFields::ofType($type) as $setting) {
                if ($setting['type'] === 'secret') {
                    $secrets[] = HardwareSettingFields::FIELD.'.'.$setting['name'];
                }
            }
        }

        return Arr::except($request->except(['_token']), $secrets);
    }

    /**
     * The types ticked, where they differ from those drawn to start that the type may read; left out where
     * they do not. A tick the type may not read is drawn disabled while it is chosen, and so is not sent: a
     * legacy reader's form left as drawn sends none, and takes its type's own starting list.
     *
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
