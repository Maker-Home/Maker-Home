<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\ApiClient\RefusalCode;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormFaults;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;

/**
 * A check-in or Start class confirmed early (docs/design.md EVT-9, INS-2). The server answers one earlier
 * than the organization's minutes before the session `tooEarly`, with the session's time in its words, and
 * takes it once it is sent again with `allowEarly`. A page that takes attendance then draws the kit's
 * confirm box with those words and one button ({@see self::box()}), which sends the same press with
 * {@see self::FIELD}; with script off the box is drawn open in the page, and its button works the same.
 * Once confirmed, the session is remembered for the person signed in, for the rest of this browser's
 * session, so the next people checked in at it, the scans of a camera and Start class are sent with
 * `allowEarly` and not each asked again. It is never sent for another session, nor for another person who
 * signs in on the same browser: each is asked.
 * Where the organization refuses an early one outright, the server's plain refusal is shown as any is.
 * A scan answered `tooEarly` is answered in the scan panel's own line instead ({@see RosterActions::scan()}).
 */
final readonly class EarlyCheckIns
{
    /** The form field that carries the confirmation. */
    public const string FIELD = 'allowEarly';

    /** Where the session keeps the sessions confirmed early, each by the person and the session. */
    private const string KEY = 'earlyCheckIns';

    /**
     * @param  Session  $session  The browser's session.
     * @param  CurrentPerson  $person  Who is signed in, whose confirmation it is.
     */
    public function __construct(
        private Session $session,
        private CurrentPerson $person,
    ) {}

    /**
     * Whether a press is sent with `allowEarly`: the form confirms it, or the person signed in confirmed
     * the session early already in this session.
     *
     * @param  Request  $request  The form.
     * @param  string  $sessionId  The session.
     */
    public function allowed(Request $request, string $sessionId): bool
    {
        return self::confirming($request) || $this->confirmed($sessionId);
    }

    /**
     * Whether the form is the confirm box's.
     *
     * @param  Request  $request  The form.
     */
    public static function confirming(Request $request): bool
    {
        return FormInput::sent($request, self::FIELD) === '1';
    }

    /**
     * Whether the person signed in confirmed the session early in this session; never for nobody.
     *
     * @param  string  $sessionId  The session.
     */
    public function confirmed(string $sessionId): bool
    {
        $key = $this->keyOf($sessionId);
        $kept = $this->session->get(self::KEY, []);

        return $key !== null && is_array($kept) && in_array($key, $kept, true);
    }

    /**
     * Remember the session as confirmed early by the person signed in, for the rest of the session.
     *
     * @param  string  $sessionId  The session.
     */
    public function remember(string $sessionId): void
    {
        $key = $this->keyOf($sessionId);
        if ($key === null || $this->confirmed($sessionId)) {
            return;
        }
        $kept = $this->session->get(self::KEY, []);
        $this->session->put(self::KEY, [...(is_array($kept) ? array_values(array_filter($kept, is_string(...))) : []), $key]);
    }

    /**
     * What a confirmation is kept under: the person signed in and the session; null where nobody is.
     *
     * @param  string  $sessionId  The session.
     */
    private function keyOf(string $sessionId): ?string
    {
        $personId = $this->person->id();

        return $personId === null ? null : $personId.'/'.$sessionId;
    }

    /**
     * The confirm box a page draws where the press its faults name was answered `tooEarly`: the server's
     * words, and the press to send again. Null for any other answer.
     *
     * @param  FormFaults  $faults  What the last form left.
     * @param  \Closure(string): ?array{action: string, method: string, confirm: string, key: ?string}  $press  The press of a form by its name, or null for a form that is none of these.
     * @return ?array{words: string, action: string, method: string, confirm: string, key: ?string}
     */
    public static function box(FormFaults $faults, \Closure $press): ?array
    {
        if ($faults->form === null || $faults->refusal?->knownCode() !== RefusalCode::TooEarly) {
            return null;
        }
        $sent = $press($faults->form);

        return $sent === null ? null : ['words' => $faults->refusal->message, ...$sent];
    }
}
