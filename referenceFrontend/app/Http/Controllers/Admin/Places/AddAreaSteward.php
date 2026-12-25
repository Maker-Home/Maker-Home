<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Places;

use App\ApiClient\ApiClient;
use App\ApiClient\GrantRoleRequest;
use App\ApiClient\HoldingLimitType;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RoleGrantLimitInput;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/areas/{placeId}/stewards`: make a person a steward of an area, from Add of the form Add
 * steward: the role chosen, given to the person picked limited to the area through the operation that gives
 * any role, which asks for a reauthentication each time (ACC-29, PRM-5).
 *
 * The person is the one a row's Add names, where the form was drawn with the people found, or else the one
 * the combobox picked; none picked is refused beside the field with nothing sent. A refusal sends the
 * browser back to the form, drawn again in the modal, in the server's words; done, the area's page draws
 * its Stewards card again. It goes with the idempotency key the form carries, so a second press gives the
 * role once (API-4).
 */
final readonly class AddAreaSteward
{
    /** The form's name on its page. */
    public const string FORM = 'stewardAdd';

    /** The form's field that names the person. */
    public const string PERSON = 'personId';

    /** The name of a found person's Add, which names them where the form was drawn with the people found. */
    public const string PICKED = 'pickedPersonId';

    /** The form's field that names the role. */
    public const string ROLE = 'roleId';

    /**
     * @param  FormOutcome  $outcome  On to the area's page, or back to the page that finds a person.
     * @param  UrlGenerator  $urls  The area's page and the page that finds a person.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Give the role.
     *
     * @param  Request  $request  The form: the role's id, the person's and the idempotency key.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $placeId = PlaceType::requiredId($request);
        $picked = trim(FormInput::text($request, self::PICKED));
        $personId = $picked !== '' ? $picked : trim(FormInput::text($request, self::PERSON));
        $backTo = $this->urls->route('admin.areas.stewards.find', ['placeId' => $placeId]);
        if ($personId === '') {
            return $this->outcome->refusedShown($request, new ShownRefusal(RefusalCode::InvalidArgument->value, 'Nothing was sent. Choose the person to make a steward.', [self::PERSON => 'Find the person and pick them.']), self::FORM, $backTo);
        }
        $given = $this->api->grantRole($personId, new GrantRoleRequest(trim(FormInput::text($request, self::ROLE)), Omitted::Field, new RoleGrantLimitInput(HoldingLimitType::Area, $placeId)), FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($given instanceof Refusal) {
            return $this->outcome->refused($request, $given, 'grantRole', self::FORM, $backTo, ['personId' => $personId]);
        }

        return $this->outcome->shown($request, $this->urls->route('admin.areas.show', ['placeId' => $placeId]), ShowPlace::STEWARDS);
    }
}
