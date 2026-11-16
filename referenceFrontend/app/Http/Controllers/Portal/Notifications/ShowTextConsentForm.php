<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Notifications;

use App\ApiClient\ApiClient;
use App\ApiClient\Person;
use App\ApiClient\Refusal;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /portal/notifications/texts`: the form that gives consent to texts (docs/design.md MSG-9, D94), a
 * form's own page, which the Notifications page opens in a modal over itself. It shows the words the
 * server gives for the consent (`readPersonTextConsent`) and the number texts would go to, the person's
 * own phone number from their record (`readPerson`), and one button that agrees to those words at that
 * number. With no phone number on record it says to add one on the profile, and draws no button. Two
 * calls.
 */
final readonly class ShowTextConsentForm
{
    /** The page's title. */
    public const string TITLE = 'Agree to texts';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose consent it is.
     * @param  PortalAnswers  $answers  The page when the API refuses.
     * @param  Session  $session  What the last form left.
     * @param  UrlGenerator  $urls  The Notifications page, the profile and where the form is sent.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private PortalAnswers $answers,
        private Session $session,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $record = $this->person->record();
        if (! $record instanceof Person) {
            return $this->answers->refusedPage($record ?? PortalRefusals::unreadable(), 'readPerson', self::TITLE);
        }
        $consent = $this->api->readPersonTextConsent($record->id);
        if ($consent instanceof Refusal) {
            return $this->answers->refusedPage($consent, 'readPersonTextConsent', self::TITLE);
        }

        return new Response($this->views->make('portal.notifications.texts', [
            'consent' => $consent,
            'wording' => array_values(array_filter(array_map(trim(...), explode("\n", $consent->wording)), static fn (string $line): bool => $line !== '')),
            'phone' => $record->phone !== null && trim($record->phone) !== '' ? $record->phone : null,
            'action' => $this->urls->route('portal.notifications.texts.give'),
            'back' => $this->urls->route('portal.notifications'),
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }
}
