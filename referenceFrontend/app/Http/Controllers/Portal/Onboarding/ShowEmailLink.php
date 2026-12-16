<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Onboarding;

use App\ApiClient\ApiPool;
use App\ApiClient\PersonInclude;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Portal\OnboardingSignatureRequests;
use App\Services\Portal\PortalResponses;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\OnboardingAgreements;
use App\Support\Portal\OnboardingFrom;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/onboarding/{personId}/signature-requests/email`: Email the link, under More on step 1 of a
 * person's onboarding (docs/design.md MEM-22, AGR-6, createPersonSignatureRequest), a form's own page that
 * the person's page opens in the modal. The person is read with their agreements, for the one the step's
 * address names ({@see OnboardingAgreements}), while they are not current in it. Where an email address is on record the link
 * goes there, unless another is typed; otherwise an address is typed. The form carries an idempotency key
 * ({@see IdempotencyKeys}), so a second press sends no second link.
 */
final readonly class ShowEmailLink
{
    /** The page's title. */
    public const string TITLE = 'Email the link';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalResponses  $responses  The page when the person cannot be read.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  UrlGenerator  $urls  The person's page and the form's address.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private PortalResponses $responses,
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
        $this->access->token();
        $person = $this->pool->readPerson($personId, PersonInclude::Agreements->value)->answer();
        if ($person instanceof Refusal) {
            return $this->responses->refusedPage($person, 'readPerson', self::TITLE);
        }

        return new Response($this->views->make('portal.onboarding.emailLink', [
            'title' => self::TITLE,
            'person' => $person,
            'agreements' => OnboardingAgreements::named($person->included?->agreements->items ?? [], $request),
            'onRecord' => is_string($person->email) && $person->email !== '',
            'back' => $this->urls->route('portal.onboarding.person', ['personId' => $personId, ...OnboardingFrom::query($request)]),
            'action' => $this->urls->route('portal.onboarding.signatureRequests', ['personId' => $personId, ...OnboardingFrom::query($request)]),
            'idempotencyKey' => $this->keys->forForm($request, OnboardingSignatureRequests::EMAIL_FORM),
        ])->render());
    }
}
