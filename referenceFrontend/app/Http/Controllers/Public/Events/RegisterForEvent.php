<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Omitted;
use App\ApiClient\Person;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\RegisterForEventRequest;
use App\ApiClient\RegisterForEventRequestWaiver;
use App\ApiClient\Registration;
use App\ApiClient\RegistrationState;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /events/{eventId}/registrations`: the person signed in registers for an event from its panel
 * (docs/design.md EVT-3, EVT-12, AGE-6, `registerForEvent`), themselves, or, as a guardian, the children
 * they tick, with or without themselves. The waiver is signed in the same call where its box is ticked,
 * with the version the panel drew and the person's name as their record holds it. Where there is something
 * to pay, the server charges their saved card; the frontend sends no amount and no card.
 *
 * The form carries the idempotency key its page drew, so a second press registers once. Every answer goes
 * back to the event's page: registered, or the payment going through, said on the panel; or the server's
 * refusal, drawn on the panel in its own words with who was ticked put back.
 */
final readonly class RegisterForEvent
{
    /** What the panel says once the server has registered everyone and nothing is left to pay. */
    public const string DONE = 'You are registered.';

    /** What the panel says where nobody is ticked. */
    public const string NOBODY = 'Choose who is coming.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Who registers, and their children.
     * @param  FormOutcome  $outcome  Back to the event's page.
     * @param  UrlGenerator  $urls  The event's page.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Register.
     *
     * @param  Request  $request  The form: its idempotency key, who is coming, and the waiver's tick.
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(Request $request, string $eventId): RedirectResponse
    {
        $backTo = $this->urls->route('events.event', ['eventId' => $eventId]);
        $token = $this->person->token();
        $record = $this->person->record();
        if (! $token instanceof CurrentToken || ! $record instanceof Person) {
            return $this->outcome->refused($request, $token instanceof Refusal ? $token : PortalRefusals::unreadable(), 'readCurrentToken', MemberSide::REGISTER_FORM, $backTo);
        }
        $coming = $this->coming($request, $token->personId);
        if ($coming === []) {
            return $this->outcome->refused($request, new Refusal(new RefusalError(RefusalCode::Malformed->value, self::NOBODY, 'No one who may be registered was ticked.', ['who' => self::NOBODY], null, null)), 'registerForEvent', MemberSide::REGISTER_FORM, $backTo);
        }
        $personId = in_array($token->personId, $coming, true) ? $token->personId : $coming[0];
        $childIds = array_values(array_filter($coming, static fn (string $id): bool => $id !== $personId));
        $version = FormInput::wholeNumberOf(FormInput::text($request, 'waiverVersion'));
        $waiver = FormInput::ticked($request, 'waiver') && $version !== null && $version > 0
            ? new RegisterForEventRequestWaiver($version, $record->name)
            : Omitted::Field;
        $made = $this->api->registerForEvent(
            $personId,
            new RegisterForEventRequest($eventId, $childIds === [] ? Omitted::Field : $childIds, $waiver),
            FormInput::text($request, IdempotencyKeys::FIELD),
        );
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'registerForEvent', MemberSide::REGISTER_FORM, $backTo);
        }
        $paying = array_filter($made->registrations, static fn (Registration $registration): bool => $registration->state === RegistrationState::AwaitingPayment);

        return $this->outcome->done($request, $backTo, $paying === [] ? self::DONE : MemberSide::PAYING_WORDS);
    }

    /**
     * Who is coming: the person alone where the form asks no one, else each one ticked who is the person
     * or one of their children, in the order ticked. Anyone else named is left out.
     *
     * @param  Request  $request  The form.
     * @param  string  $ownId  The person's own id.
     * @return list<string>
     */
    private function coming(Request $request, string $ownId): array
    {
        if (! FormInput::ticked($request, 'whoAsked')) {
            return [$ownId];
        }
        $coming = [];
        foreach (FormInput::values($request, 'who') as $id) {
            if (($id === $ownId || $this->person->isGuardianOf($id)) && ! in_array($id, $coming, true)) {
                $coming[] = $id;
            }
        }

        return $coming;
    }
}
