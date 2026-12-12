<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Notifications;

use App\ApiClient\ApiPool;
use App\ApiClient\Person;
use App\ApiClient\Refusal;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalResponses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/notifications/texts`: the form that confirms the person's phone number and gives consent
 * to texts (docs/design.md MSG-9, D94, D230), a form's own page, which the Notifications page opens in a
 * modal over itself. Each step is drawn here, at this one address, as {@see TextConsentSteps} keeps it:
 * first the number texts would go to, the person's own phone number from their record (`readPerson`),
 * with Continue, which asks for a code; then the field for the code, with Confirm and "Send a new code";
 * and, once the number is confirmed, the words the server gives for the consent
 * (`readPersonTextConsent`) with one button that agrees to them at that number. The first two steps draw
 * the answers of their forms in a modal opened here; the wording is read only at its own step. With no
 * phone number on record it says to add one on the profile, and draws no button.
 */
final readonly class ShowTextConsentForm
{
    /** The page's title. */
    public const string TITLE = 'Agree to texts';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalPerson  $person  Whose consent it is.
     * @param  PortalResponses  $responses  The page when the API refuses.
     * @param  Session  $session  What the last form left.
     * @param  TextConsentSteps  $steps  Which step the form is at.
     * @param  IdempotencyKeys  $keys  The key the form that asks for a code carries.
     * @param  UrlGenerator  $urls  The Notifications page, the profile and where the form is sent.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private PortalPerson $person,
        private PortalResponses $responses,
        private Session $session,
        private TextConsentSteps $steps,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last form left.
     */
    public function __invoke(Request $request): Response
    {
        $record = $this->person->record();
        if (! $record instanceof Person) {
            return $this->responses->refusedPage($record ?? PortalRefusals::unreadable(), 'readPerson', self::TITLE);
        }
        $phone = $record->phone !== null && trim($record->phone) !== '' ? $record->phone : null;
        $step = $phone === null ? TextConsentSteps::START : $this->steps->stepFor($phone);
        if ($phone === null || $step !== TextConsentSteps::WORDING) {
            return new Response($this->views->make('portal.notifications.texts', [
                'step' => $step,
                'phone' => $phone,
                'textedTo' => $phone === null ? null : ($this->steps->textedTo($phone) ?? $phone),
                'begin' => $this->urls->route('portal.notifications.texts.confirm'),
                'answer' => $this->urls->route('portal.notifications.texts.answer'),
                'key' => $this->keys->forForm($request, BeginPhoneConfirmation::FORM),
                'back' => $this->urls->route('portal.notifications'),
                'faults' => FormFaults::fromSession($this->session),
            ])->render());
        }
        $consent = $this->pool->readPersonTextConsent($record->id)->answer();
        if ($consent instanceof Refusal) {
            return $this->responses->refusedPage($consent, 'readPersonTextConsent', self::TITLE);
        }

        return new Response($this->views->make('portal.notifications.texts', [
            'step' => $step,
            'consent' => $consent,
            'etag' => RecordTags::forForm($request, GiveTextConsent::FORM, $consent->etag),
            'wording' => array_values(array_filter(array_map(trim(...), explode("\n", $consent->wording)), static fn (string $line): bool => $line !== '')),
            'phone' => $phone,
            'action' => $this->urls->route('portal.notifications.texts.give'),
            'back' => $this->urls->route('portal.notifications'),
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }
}
