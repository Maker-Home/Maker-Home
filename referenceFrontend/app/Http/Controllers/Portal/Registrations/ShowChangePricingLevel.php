<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Registrations;

use App\ApiClient\ApiPool;
use App\ApiClient\CurrentToken;
use App\ApiClient\PaymentsSavedMethodList;
use App\ApiClient\PricingLevelChangeOption;
use App\ApiClient\Refusal;
use App\ApiClient\Registration;
use App\Http\Controllers\Public\Sessions\MemberSides;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalResponses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Kit\NoPermission;
use App\Support\Portal\OptionChangeWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/registrations/{registrationId}/option`: Change option, the form that changes a
 * registration's option, its pricing level (docs/design.md EVT-44, W-134, `readRegistration`,
 * `readSession`). A person's registrations, an admin's list of who is registered and an instructor's card
 * open it in the modal ({@see OptionChangePlace}), and it is a page of its own with script off. It lists each
 * other option the session offers, as the registration's read gives them, with what a change to it costs or
 * gives back now, a sold-out one drawn disabled; where the server says the caller may not change it now, it
 * says why and draws the press disabled. A registration of someone else's is answered by the API as one that
 * does not exist.
 *
 * Where an option costs more, the page asks how it is paid (EVT-44, PAY-19). A person chooses their saved
 * card, `listPersonPaymentMethods`, which is charged at once, or another card, typed at the checkout; with no
 * saved card, the checkout alone. An admin or an instructor chooses to charge the payer's saved card, drawn
 * disabled with the kit's words for a person who may not charge any invoice, or to show the code the person
 * scans to pay on their own phone. The form carries back, for each option, what the saved card is charged,
 * the option's `amountDue` ({@see OptionChangeWords::SHOWN}), so the card is charged only an amount this page
 * showed.
 */
final readonly class ShowChangePricingLevel
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalResponses  $responses  The page when the API refuses the registration or its session.
     * @param  IdempotencyKeys  $keys  The key the form sends once.
     * @param  Session  $sessionStore  What the last sending of the form left.
     * @param  UrlGenerator  $urls  The page Cancel goes back to.
     * @param  OrganizationTime  $organization  The time zone a moment is said in.
     * @param  Factory  $views  Blade.
     * @param  PortalPerson  $person  Who is signed in, whose saved card a person pays with.
     * @param  CurrentPerson  $access  Whether an admin may charge the payer's saved card.
     */
    public function __construct(
        private ApiPool $pool,
        private PortalResponses $responses,
        private IdempotencyKeys $keys,
        private Session $sessionStore,
        private UrlGenerator $urls,
        private OrganizationTime $organization,
        private Factory $views,
        private PortalPerson $person,
        private CurrentPerson $access,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the page it was opened from.
     * @param  string  $registrationId  The registration, from the path.
     */
    public function __invoke(Request $request, string $registrationId): Response
    {
        $this->access->token();
        $registration = $this->pool->readRegistration($registrationId)->answer();
        if ($registration instanceof Refusal) {
            return $this->responses->refusedPage($registration, 'readRegistration', OptionChangeWords::TITLE);
        }
        $session = $this->pool->readSession($registration->session->id)->answer();
        if ($session instanceof Refusal) {
            return $this->responses->refusedPage($session, 'readSession', OptionChangeWords::TITLE);
        }
        $place = OptionChangePlace::tryFrom(FormInput::query($request, OptionChangePlace::FIELD) ?? '') ?? OptionChangePlace::Registrations;
        [$route, $parameters] = $place->back($registration->session->id);

        return new Response($this->views->make('portal.registrations.option', [
            'registration' => $registration,
            'session' => $session,
            'place' => $place,
            'notNow' => $registration->mayChangePricingLevel ? null : OptionChangeWords::notNow($registration, $this->organization->zone()),
            'back' => $this->urls->route($route, $parameters),
            'faults' => FormFaults::fromSession($this->sessionStore),
            'key' => $this->keys->forForm($request, ChangePricingLevel::FORM),
            'payWith' => $this->payWith($registration, $place),
        ])->render());
    }

    /**
     * How a dearer option may be paid, where one costs more: each way by its value, its words and, where it
     * is drawn disabled, why; null where nothing costs more, or a person has no saved card, so the checkout
     * is the one way.
     *
     * @param  Registration  $registration  The registration, with the options it may change to.
     * @param  OptionChangePlace  $place  The page it was opened from.
     * @return ?array{choices: array<string, string>, disabled: array<string, string>, chosen: string}
     */
    private function payWith(Registration $registration, OptionChangePlace $place): ?array
    {
        $dearer = array_filter($registration->pricingLevelChanges ?? [], static fn (PricingLevelChangeOption $option): bool => ($option->cost->amount ?? 0) > 0);
        if ($dearer === []) {
            return null;
        }
        if ($place->paidByCode()) {
            $may = $this->access->mayCall('payInvoiceWithSavedMethod');

            return [
                'choices' => [OptionChangeWords::CODE => OptionChangeWords::CODE_CHOICE_WORDS, OptionChangeWords::CHARGE => OptionChangeWords::CHARGE_WORDS],
                'disabled' => $may ? [] : [OptionChangeWords::CHARGE => NoPermission::WORDS],
                'chosen' => OptionChangeWords::CODE,
            ];
        }
        $token = $this->person->token();
        $methods = $token instanceof CurrentToken ? $this->pool->listPersonPaymentMethods($token->person->id)->answer() : null;
        $saved = $methods instanceof PaymentsSavedMethodList ? $methods->items[0] ?? null : null;
        if ($saved === null) {
            return null;
        }

        return [
            'choices' => [OptionChangeWords::SAVED => 'Saved card: '.MemberSides::methodWords($saved), OptionChangeWords::ANOTHER => OptionChangeWords::ANOTHER_WORDS],
            'disabled' => [],
            'chosen' => OptionChangeWords::SAVED,
        ];
    }
}
