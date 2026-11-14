<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\CreatePersonRequest;
use App\ApiClient\PersonSummary;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people`: make a record for a person (docs/design.md MEM-1, MEM-14, createPerson). The new
 * person's page then shows the people already on record whom the API says they look like, as a warning
 * with a way to review a merge: it is not a refusal.
 */
final readonly class CreatePerson
{
    /** Where the people the new person looks like are flashed for their page. */
    public const string LOOKS_LIKE_KEY = 'adminLooksLike';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PersonPages  $pages  The person's page.
     * @param  UrlGenerator  $urls  The form's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private PersonPages $pages,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $input = new PersonInput($request);
        $made = $this->api->createPerson(new CreatePersonRequest(
            $input->text('name'),
            $input->textOrNone('email'),
            $input->textOrNone('phone'),
            $input->postalAddress(),
            $input->emergencyContact(),
            $input->textOrNone('dateOfBirth'),
        ));
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'createPerson', 'create', $this->urls->route('admin.people.create'));
        }
        $request->session()->flash(self::LOOKS_LIKE_KEY, array_map(static fn (PersonSummary $person): array => $person->toArray(), $made->possibleDuplicates));

        // A caller who may add a person and not see them is answered without the record.
        $next = $made->person === null ? $this->urls->route('admin.people.index') : $this->pages->person($made->person->id);

        return $this->outcome->done($request, $next, 'The person was added.');
    }
}
