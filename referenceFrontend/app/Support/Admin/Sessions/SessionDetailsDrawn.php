<?php

declare(strict_types=1);

namespace App\Support\Admin\Sessions;

use App\ApiClient\Session;
use App\ApiClient\SessionRange;
use App\ApiClient\SessionRangeCounts;
use App\Http\Controllers\Admin\Sessions\SessionInput;
use App\Support\Admin\FormFaults;
use Illuminate\Http\Request;

/**
 * What the views of a session's fields share as they are drawn (admin/sessions/facts.blade.php, with
 * admin/sessions/whoCanAttend.blade.php and admin/sessions/registrationAndPrices.blade.php): the value a field
 * stands at, as typed after a refusal or as the record holds it ({@see now()}). A view that draws one
 * section alone takes it from here, so it draws its fields as the form that draws every section does. It
 * also says which sessions of a run the choice of range is drawn with ({@see rangeChosen()}), which the
 * buttons and lines that follow that choice are drawn by.
 */
final class SessionDetailsDrawn
{
    /**
     * The value a field stands at: as it was typed where the form was sent back refused and kept what was
     * typed, and otherwise as the record holds it, by the field's dotted name.
     *
     * @param  Request  $request  The page's request, with what the form's last sending left.
     * @param  FormFaults  $faults  The page's faults, which name the form sent back.
     * @param  string  $form  The form's name.
     * @param  bool  $typedKept  Whether the refusal kept what was typed.
     * @param  array<string, string>  $values  Each field's value as the record holds it.
     * @return \Closure(string): string
     */
    public static function now(Request $request, FormFaults $faults, string $form, bool $typedKept, array $values): \Closure
    {
        $refused = $faults->form === $form && $typedKept;

        return static function (string $field) use ($request, $refused, $values): string {
            if (! $refused) {
                return $values[$field] ?? '';
            }
            $old = $request->old($field);

            return is_scalar($old) ? (string) $old : '';
        };
    }

    /**
     * The range a form's choice of which sessions of a run is drawn with (admin/sessions/rangeChoice.blade.php):
     * the one sent where the form came back refused, else This session; null where the one it would be is
     * disabled, since a choice that would change no session is drawn with none chosen.
     *
     * @param  Request  $request  The page's request, with what the form's last sending left.
     * @param  SessionRangeCounts  $ranges  The ranges the session's read answered.
     * @param  FormFaults  $faults  The page's faults, which name the form sent back.
     * @param  string  $form  The form's name.
     * @param  bool  $thisEventOpen  Whether This session is offered whatever its count.
     */
    public static function rangeChosen(Request $request, SessionRangeCounts $ranges, FormFaults $faults, string $form, bool $thisEventOpen = false): ?string
    {
        $counts = [
            SessionRange::ThisSession->value => $ranges->thisSession,
            SessionRange::ThisAndFollowing->value => $ranges->thisAndFollowing,
            SessionRange::AllSessions->value => $ranges->allSessions,
        ];
        $sent = $faults->form === $form ? $request->old(SessionInput::RANGE) : null;
        $chosen = is_string($sent) && isset($counts[$sent]) ? $sent : SessionRange::ThisSession->value;
        $count = $counts[$chosen];
        $off = $count !== null && $count->sessions === 0 && ! ($thisEventOpen && $chosen === SessionRange::ThisSession->value);

        return $off ? null : $chosen;
    }
}
