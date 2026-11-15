<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\SignIn\SignedInSession;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /events/{eventId}/waiver/{agreementKey}/{versionNumber}`: the text of the waiver a person signs
 * as they register for an event, the version the event's panel asks them to tick (docs/design.md EVT-12,
 * `readAgreementVersion`, which anyone may read), with the way back to the event. Its text is drawn as
 * plain text, one paragraph a line. A version or an agreement that is not there is the not-found page; any
 * other refusal is drawn in the server's words.
 */
final readonly class ShowEventWaiver
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  Factory  $views  Blade.
     * @param  SignedInSession  $session  Whether a person is signed in here, for the layout.
     * @param  OrganizationTime  $organization  The organization's name, for a visitor's layout.
     * @param  RefusalsForPeople  $refusals  A refusal as the page shows it.
     * @param  UrlGenerator  $urls  The event's page.
     */
    public function __construct(
        private ApiClient $api,
        private Factory $views,
        private SignedInSession $session,
        private OrganizationTime $organization,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  string  $eventId  The event the page leads back to.
     * @param  string  $agreementKey  The waiver's key.
     * @param  string  $versionNumber  The version's number.
     *
     * @throws NotFoundHttpException When the server has no such version to give.
     */
    public function __invoke(string $eventId, string $agreementKey, string $versionNumber): Response
    {
        $signedIn = $this->session->isSignedIn();
        $here = $this->urls->route('events.waiver', ['eventId' => $eventId, 'agreementKey' => $agreementKey, 'versionNumber' => $versionNumber], false);
        $page = [
            'signedIn' => $signedIn,
            'organizationName' => $signedIn ? null : $this->organization->name(),
            'here' => $here,
        ];
        $version = $this->api->readAgreementVersion($agreementKey, $versionNumber);
        if ($version instanceof Refusal) {
            $shown = $this->refusals->forPerson($version, 'readAgreementVersion');
            if ($shown->knownCode() === RefusalCode::NotFound) {
                throw new NotFoundHttpException;
            }

            return new Response($this->views->make('public.events.refused', [...$page, 'refusal' => $shown])->render(), AdminAnswers::statusOf($shown));
        }
        $lines = preg_split('/\R/u', $version->text) ?: [];

        return new Response($this->views->make('public.events.waiver', [
            ...$page,
            'paragraphs' => array_values(array_filter(array_map(trim(...), $lines), static fn (string $line): bool => $line !== '')),
            'back' => $this->urls->route('events.event', ['eventId' => $eventId]),
        ])->render());
    }
}
