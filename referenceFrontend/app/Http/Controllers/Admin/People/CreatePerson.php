<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\CreatePersonRequest;
use App\ApiClient\Omitted;
use App\ApiClient\PersonSummary;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people`: make a record for a person (docs/design.md MEM-1, MEM-14, createPerson). The new
 * person's page then shows the people already on record whom the API says they look like, as a warning
 * with a way to review a merge: it is not a refusal. The form carries the idempotency key its page drew,
 * so a second press, or a press again after an answer whose outcome is not known, makes no second person
 * (API-4, R64). The legal name is sent as typed, and the display name only where one was typed, since
 * the API makes it a copy of the legal name when it is left out (MEM-13).
 */
final readonly class CreatePerson
{
    /** The form's name on its page. */
    public const string FORM = 'create';

    /** The name the people the new person looks like are kept under for their page. */
    public const string LOOKS_LIKE = 'looksLike';

    /** Where the session holds them for that page. */
    public const string LOOKS_LIKE_KEY = AdminFeedback::KEPT.'.'.self::LOOKS_LIKE;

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
            legalName: $input->text('legalName'),
            displayName: $input->textOrNone('displayName') ?? Omitted::Field,
            email: $input->textOrNone('email'),
            phone: $input->textOrNone('phone'),
            postalAddress: $input->postalAddress(),
            emergencyContact: $input->emergencyContact(),
            dateOfBirth: $input->textOrNone('dateOfBirth'),
        ), FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'createPerson', self::FORM, $this->urls->route('admin.people.create'));
        }
        $this->outcome->keep(self::LOOKS_LIKE, array_map(static fn (PersonSummary $person): array => $person->toArray(), $made->possibleDuplicates));

        return $this->outcome->done($request, $this->pages->person($made->person->id), 'The person was added.');
    }
}
