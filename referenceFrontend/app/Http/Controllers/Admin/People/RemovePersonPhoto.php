<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/people/{personId}/photo`: remove a person's photo (docs/design.md MEM-13,
 * removePersonPhoto), from the "are you sure" in the Details card of the person's page; with it goes its
 * place in the directory and on the page of a class they teach. Back to the person's page, which says
 * so, or shows the API's refusal in the Details card.
 */
final readonly class RemovePersonPhoto
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The person's page.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $page = $this->urls->route('admin.people.show', ['personId' => $personId]);
        $removed = $this->api->removePersonPhoto($personId);
        if ($removed instanceof Refusal) {
            return $this->outcome->refused($request, $removed, 'removePersonPhoto', SetPersonPhoto::FORM, $page);
        }

        return $this->outcome->done($request, $page, 'The photo was removed.');
    }
}
