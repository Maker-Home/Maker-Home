<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Registrations;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\OrganizationTime;
use App\Services\Portal\PortalAnswers;
use App\Support\Admin\FormFaults;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\OptionChangeWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/registrations/{eventRegistrationId}/option`: Change option, the form that changes a
 * registration's option, its pricing level (docs/design.md EVT-44, W-134, `readEventRegistration`,
 * `readEvent`). A person's registrations, an admin's list of who is registered and an instructor's card
 * open it in the modal ({@see OptionChangePlace}), and it is a page of its own with script off. It lists each
 * other option the event offers, as the registration's read gives them, with what a change to it costs or
 * gives back now, a sold-out one drawn disabled; where the server says the caller may not change it now, it
 * says why and draws the press disabled. A registration of someone else's is answered by the API as one that
 * does not exist.
 */
final readonly class ShowChangePricingLevel
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalAnswers  $answers  The page when the API refuses the registration or its event.
     * @param  IdempotencyKeys  $keys  The key the form sends once.
     * @param  Session  $session  What the last sending of the form left.
     * @param  UrlGenerator  $urls  The page Cancel goes back to.
     * @param  OrganizationTime  $organization  The time zone a moment is said in.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalAnswers $answers,
        private IdempotencyKeys $keys,
        private Session $session,
        private UrlGenerator $urls,
        private OrganizationTime $organization,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the page it was opened from.
     * @param  string  $eventRegistrationId  The registration, from the path.
     */
    public function __invoke(Request $request, string $eventRegistrationId): Response
    {
        $registration = $this->api->readEventRegistration($eventRegistrationId);
        if ($registration instanceof Refusal) {
            return $this->answers->refusedPage($registration, 'readEventRegistration', OptionChangeWords::TITLE);
        }
        $event = $this->api->readEvent($registration->eventId);
        if ($event instanceof Refusal) {
            return $this->answers->refusedPage($event, 'readEvent', OptionChangeWords::TITLE);
        }
        $place = OptionChangePlace::tryFrom(FormInput::query($request, OptionChangePlace::FIELD) ?? '') ?? OptionChangePlace::Registrations;
        [$route, $parameters] = $place->back($registration->eventId);

        return new Response($this->views->make('portal.registrations.option', [
            'registration' => $registration,
            'event' => $event,
            'place' => $place,
            'notNow' => $registration->mayChangePricingLevel ? null : OptionChangeWords::notNow($registration, $this->organization->zone()),
            'back' => $this->urls->route($route, $parameters),
            'faults' => FormFaults::fromSession($this->session),
            'key' => $this->keys->forForm($request, ChangePricingLevel::FORM),
        ])->render());
    }
}
