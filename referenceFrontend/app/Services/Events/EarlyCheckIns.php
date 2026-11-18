<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\ApiClient\RefusalCode;
use App\Support\Admin\FormFaults;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;

/**
 * A check-in or Start class confirmed early (docs/design.md EVT-9, INS-2). The server answers one earlier
 * than the organization's minutes before the meeting `tooEarly`, with the meeting's time in its words, and
 * takes it once it is sent again with `allowEarly`. A page that takes attendance then draws the kit's
 * confirm box with those words and one button ({@see self::box()}), which sends the same press with
 * {@see self::FIELD}; with script off the box is drawn open in the page, and its button works the same.
 * Once confirmed, the class is remembered for the rest of this browser's session, so the next people
 * checked in, the scans of a camera and Start class are sent with `allowEarly` and not each asked again.
 * Where the organization refuses an early one outright, the server's plain refusal is shown as any is.
 */
final readonly class EarlyCheckIns
{
    /** The form field that carries the confirmation. */
    public const string FIELD = 'allowEarly';

    /** Where the session keeps the classes confirmed early, by their ids. */
    private const string KEY = 'earlyCheckIns';

    /**
     * @param  Session  $session  The browser's session.
     */
    public function __construct(
        private Session $session,
    ) {}

    /**
     * Whether a press is sent with `allowEarly`: the form confirms it, or the class was confirmed early
     * already in this session.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The class.
     */
    public function allowed(Request $request, string $eventId): bool
    {
        return self::confirming($request) || $this->confirmed($eventId);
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
     * Whether the class was confirmed early in this session.
     *
     * @param  string  $eventId  The class.
     */
    public function confirmed(string $eventId): bool
    {
        $kept = $this->session->get(self::KEY, []);

        return is_array($kept) && in_array($eventId, $kept, true);
    }

    /**
     * Remember the class as confirmed early for the rest of the session.
     *
     * @param  string  $eventId  The class.
     */
    public function remember(string $eventId): void
    {
        if ($this->confirmed($eventId)) {
            return;
        }
        $kept = $this->session->get(self::KEY, []);
        $this->session->put(self::KEY, [...(is_array($kept) ? array_values(array_filter($kept, is_string(...))) : []), $eventId]);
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
