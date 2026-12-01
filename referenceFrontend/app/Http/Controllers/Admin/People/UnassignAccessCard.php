<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\Lists\OpenedFrom;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/accessCards/{accessCardId}/removal`: unassign one of a person's access
 * cards (docs/design.md ACC-18, unassignAccessCard), behind an "are you sure" on its row in the Access
 * section of the person's page, which the browser goes back to. The card stops opening doors and machines at once. The
 * operation asks a recent reauthentication where the card is another person's, so the first answer may
 * draw the dialog that confirms it is you, whose one answer sends the form again. Unassigning is the same
 * whether it is sent once or twice, so the operation takes no idempotency key. A refusal is drawn beside
 * the card's row in the API's words.
 */
final readonly class UnassignAccessCard
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PersonPages  $pages  The Access section of the person's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private PersonPages $pages,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form.
     * @param  string  $personId  The person's id, from the path.
     * @param  string  $accessCardId  The access card's id, from the path.
     */
    public function __invoke(Request $request, string $personId, string $accessCardId): RedirectResponse
    {
        $backTo = $this->pages->access($personId, OpenedFrom::keptOrSent($request));
        $unassigned = $this->api->unassignAccessCard($personId, $accessCardId);
        if ($unassigned instanceof Refusal) {
            return $this->outcome->refused($request, $unassigned, 'unassignAccessCard', PersonAccessReader::formFor($accessCardId), $backTo, ['personId' => $personId, 'accessCardId' => $accessCardId]);
        }

        return $this->outcome->done($request, $backTo, $unassigned->name.' was unassigned.');
    }
}
