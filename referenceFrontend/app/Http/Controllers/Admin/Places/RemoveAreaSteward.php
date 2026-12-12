<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Places;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/areas/{placeId}/stewards/{personId}/{roleGrantId}`: end a steward's holding of a role limited
 * to an area (docs/design.md ACC-29, PRM-5, PRM-7), from the "are you sure" of Remove on their row of the
 * area's Stewards card, through the operation that ends any holding (`endRoleGrant`), which asks for a
 * reauthentication each time. The API refuses one's own and the last system admin's. A refusal is shown in
 * the server's words, inside the card; done, the card is drawn again.
 */
final readonly class RemoveAreaSteward
{
    /** The name a refusal of Remove is kept under, drawn inside the Stewards card. */
    public const string FORM = 'stewardRemove';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the area's page.
     * @param  UrlGenerator  $urls  The area's page.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * End the holding.
     *
     * @param  Request  $request  The box's form, which carries nothing but its path.
     * @param  string  $personId  The steward's id, from the path.
     * @param  string  $roleGrantId  The holding's id, from the path.
     */
    public function __invoke(Request $request, string $personId, string $roleGrantId): RedirectResponse
    {
        $placeId = PlaceType::requiredId($request);
        $page = $this->urls->route('admin.areas.show', ['placeId' => $placeId]);
        $ended = $this->api->endRoleGrant($personId, $roleGrantId);
        if ($ended instanceof Refusal) {
            return $this->outcome->refused($request, $ended, 'endRoleGrant', self::FORM, $page, ['personId' => $personId, 'roleGrantId' => $roleGrantId]);
        }

        return $this->outcome->shown($request, $page, ShowPlace::STEWARDS);
    }
}
