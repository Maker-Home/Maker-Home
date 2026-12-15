<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiClient;
use App\ApiClient\ApplyToTeachRequest;
use App\ApiClient\CurrentToken;
use App\ApiClient\OfferToTeachRequest;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\TeachingOffer;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use App\Support\Portal\PortalRefusals;
use App\Support\Portal\TeachingChoice;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/teaching/applications`: Send, from Interested in teaching a program ({@see ShowApplyToTeach}),
 * for the signed-in person with the key the form drew, so a second press sends once. The line chosen
 * (`pick`, {@see TeachingChoice}) says what it makes, each by its own operation:
 *
 * - **An instructor application** (`applyToTeach`, docs/design.md EVT-41), for a program, with What you know
 *   about it. The Teaching page then says "Application sent" once.
 * - **An offer to teach a program** (`offerToTeach`, EVT-18), with the dates filled in, each read in the
 *   organization's time zone as the admin's Accept reads a start, at least one required, and What you know
 *   about it as its note. The Teaching page then says "Offer sent" once.
 * - **An offer to teach a class** (`offerToTeach`), with What you know about it as its note and no date.
 *
 * Nothing chosen, What you know about it left empty, or an offer for a program with no date is refused at
 * its field with no call. A refusal goes back to the form in the server's words, at its field, what was
 * chosen and typed kept; a refusal of the program or the class stands at the dropdown too. A press of
 * "+ Add date" or a date's Remove sent with script off sends nothing and draws the form again with one
 * row more or one row less ({@see FormOutcome::rowsChanged()}).
 */
final readonly class ApplyToTeach
{
    /** The form's name on its page. */
    public const string FORM = 'applyToTeach';

    /** What the Teaching page says once an application is sent. */
    public const string SENT = 'Application sent';

    /** What the Teaching page says once an offer is sent. */
    public const string OFFER_SENT = 'Offer sent';

    /** What the form says where nothing is chosen. */
    public const string PROGRAM_NEEDED = 'Choose a class.';

    /** What the form says where What you know about it is left empty. */
    public const string NOTE_NEEDED = 'Say what you know about it.';

    /** What the form says where an offer for a program has no date. */
    public const string DATE_NEEDED = 'Give a date and a time you can teach.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Who applies or offers.
     * @param  OrganizationTime  $time  Reads the dates typed.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The form's page and the Teaching page.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private OrganizationTime $time,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $backTo = $this->urls->route('portal.teaching.applications.new');
        $rows = $this->outcome->rowsChanged($request, self::FORM, $backTo);
        if ($rows !== null) {
            return $rows;
        }
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::FORM, $backTo);
        }
        $pick = TeachingChoice::read(FormInput::text($request, 'pick'));
        $note = trim(FormInput::text($request, 'note'));
        $key = FormInput::text($request, IdempotencyKeys::FIELD);
        $operation = $pick !== null && $pick['makes'] !== TeachingChoice::APPLY ? 'offerToTeach' : 'applyToTeach';
        $sent = match (true) {
            $pick === null => self::notSent(self::PROGRAM_NEEDED, 'no program is chosen', ['pick' => self::PROGRAM_NEEDED]),
            $note === '' => self::notSent(self::NOTE_NEEDED, 'what the person knows is empty', ['note' => self::NOTE_NEEDED]),
            $pick['makes'] === TeachingChoice::APPLY => $this->api->applyToTeach($token->person->id, new ApplyToTeachRequest($pick['id'], $note), $key),
            $pick['makes'] === TeachingChoice::OFFER_CLASS => $this->api->offerToTeach($token->person->id, new OfferToTeachRequest(sessionId: $pick['id'], note: $note), $key),
            default => $this->offerProgram($request, $token, $pick['id'], $note, $key),
        };
        if ($sent instanceof Refusal) {
            $redirect = $this->outcome->refused($request, $sent, $operation, self::FORM, $backTo);
            $atPick = $sent->error->fields['programId'] ?? $sent->error->fields['sessionId'] ?? null;
            if (is_string($atPick)) {
                $this->outcome->alsoAtField(self::FORM, 'pick', $atPick);
            }

            return $redirect;
        }

        return $this->outcome->done($request, $this->urls->route('portal.teaching'), $operation === 'offerToTeach' ? self::OFFER_SENT : self::SENT);
    }

    /**
     * Offer to teach a program on the dates typed, or the dates it cannot send, each marked.
     *
     * @param  Request  $request  The form's request.
     * @param  CurrentToken  $token  Who offers.
     * @param  string  $programId  The program.
     * @param  string  $note  What they know about it, sent as the offer's note.
     * @param  string  $key  The form's key.
     */
    private function offerProgram(Request $request, CurrentToken $token, string $programId, string $note, string $key): TeachingOffer|Refusal
    {
        $typed = FormInput::group($request, 'starts');
        $starts = [];
        $faults = [];
        foreach ($typed as $at => $value) {
            $read = $this->time->fromField(is_string($value) ? $value : '', 'starts.'.$at);
            if ($read instanceof ShownRefusal) {
                $faults = [...$faults, ...$read->fields];
            } elseif ($read !== null) {
                $starts[] = $read;
            }
        }
        if ($starts === [] && $faults === []) {
            $faults[$typed === [] ? 'starts' : 'starts.'.array_key_first($typed)] = self::DATE_NEEDED;
        }
        if ($faults !== []) {
            return self::notSent('Some fields aren\'t valid. Check them and try again.', 'the first date is missing or a date is not a date and time', $faults);
        }

        return $this->api->offerToTeach($token->person->id, new OfferToTeachRequest(programId: $programId, starts: $starts, note: $note), $key);
    }

    /**
     * The form's own refusal of fields left empty or not valid, made with no call.
     *
     * @param  string  $words  What the person reads at the top.
     * @param  string  $why  What was wrong, for the log.
     * @param  array<string, string>  $fields  Each field at fault, with what is said beside it.
     */
    private static function notSent(string $words, string $why, array $fields): Refusal
    {
        return new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, $words, "The frontend did not send the form: {$why}.", $fields, null, null, null, null, null, null, null, null, null, null, null, null));
    }
}
