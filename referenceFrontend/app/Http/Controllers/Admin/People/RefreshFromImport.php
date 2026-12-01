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
 * `POST /admin/people/{personId}/importRefresh`: bring one person up to date from the import source on
 * the spot (docs/design.md MIG-29), by `refreshPersonFromImport`, which starts a run for that person
 * alone, from the person's page, under the members permission the operation asks and not the system one
 * of the imports page. The run is worked in the background, so the page says it was started and names
 * the run, whose state the person's page then reads (readPersonImportRefresh) and shows, its failure
 * among it; a run of the source already under way is refused, in the API's words.
 */
final readonly class RefreshFromImport
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PersonPages  $pages  The person's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private PersonPages $pages,
        private FormOutcome $outcome,
    ) {}

    /**
     * Start it.
     *
     * @param  Request  $request  The form.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $backTo = $this->pages->person($personId, OpenedFrom::keptOrSent($request));
        $run = $this->api->refreshPersonFromImport($personId);
        if ($run instanceof Refusal) {
            return $this->outcome->refused($request, $run, 'refreshPersonFromImport', 'refresh', $backTo);
        }

        return $this->outcome->done($request, $this->pages->person($personId, [...OpenedFrom::keptOrSent($request), ShowPerson::REFRESH_RUN => $run->id]), 'This person is being imported again. Reload the page in a moment to see the result.');
    }
}
