<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Onboarding;

use App\ApiClient\ApiClient;
use App\ApiClient\PersonAgreement;
use App\ApiClient\PersonInclude;
use App\ApiClient\Refusal;
use App\Services\Portal\OnboardingSignatureRequests;
use App\Services\Portal\PortalAnswers;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\OnboardingAgreements;
use App\Support\Portal\OnboardingFrom;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/onboarding/{personId}/signatureRequests/email`: Email the link, under More on step 1 of a
 * person's onboarding (docs/design.md MEM-22, AGR-6, createPersonSignatureRequest), a form's own page that
 * the person's page opens in the modal. The person is read with their agreements, for those onboarding asks
 * ({@see OnboardingAgreements}, by the course the address names) that they are not current in, which are a
 * choice where there are several. Where an email address is on record the link
 * goes there, unless another is typed; otherwise an address is typed. The form carries an idempotency key
 * ({@see IdempotencyKeys}), so a second press sends no second link.
 */
final readonly class ShowEmailLink
{
    /** The page's title. */
    public const string TITLE = 'Email the link';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalAnswers  $answers  The page when the person cannot be read.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  UrlGenerator  $urls  The person's page and the form's address.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalAnswers $answers,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $person = $this->api->readPerson($personId, PersonInclude::Agreements->value);
        if ($person instanceof Refusal) {
            return $this->answers->refusedPage($person, 'readPerson', self::TITLE);
        }

        $asked = OnboardingAgreements::asked($person->included?->agreements->items ?? [], OnboardingAgreements::courseOf($this->api, $request));

        return new Response($this->views->make('portal.onboarding.emailLink', [
            'title' => self::TITLE,
            'person' => $person,
            'agreements' => array_values(array_filter($asked, static fn (PersonAgreement $agreement): bool => ! $agreement->current)),
            'onRecord' => is_string($person->email) && $person->email !== '',
            'back' => $this->urls->route('portal.onboarding.person', ['personId' => $personId, ...OnboardingFrom::query($request)]),
            'action' => $this->urls->route('portal.onboarding.signatureRequests', ['personId' => $personId, ...OnboardingFrom::query($request)]),
            'idempotencyKey' => $this->keys->forForm($request, OnboardingSignatureRequests::EMAIL_FORM),
        ])->render());
    }
}
