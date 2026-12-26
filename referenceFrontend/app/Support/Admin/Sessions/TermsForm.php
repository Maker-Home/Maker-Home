<?php

declare(strict_types=1);

namespace App\Support\Admin\Sessions;

use App\ApiClient\Omitted;
use App\Support\Admin\FormInput;
use App\Support\Kit\TimeBefore;
use Illuminate\Http\Request;

/**
 * The group Registration and cancellation of a program's form and a session's (EVT-1, EVT-3,
 * EVT-7, EVT-43, EVT-44; admin/shared/termsFields.blade.php): when registration closes, until when a person
 * can switch pricing level and until when a cancel gives back everything, each a time before the start
 * (<x-time-before>) typed as whole hours and sent in seconds, and the cancellation fee after that deadline, a whole percent from
 * 0 to 100, sent as typed. The switch of pricing level is a program's and a session's alone. The switch
 * Use the organization's settings ({@see FOLLOWS}) heads the group: on, the deadlines follow the settings,
 * so a new record is sent null for each, since one left out would take the settings' values, or its
 * program's, as its own, and on a change each the record held is sent as null, the switch of pricing level
 * with `pricingLevelChangeAllowed` true; off, each is the record's own: the three that have a number must be
 * typed, and the switch of pricing level left empty allows none, sent as `pricingLevelChangeAllowed` false.
 * The tick Refund materials fee, a program's alone, follows the switch too. Where
 * the form draws no switch, as on a session started from another, a field left empty is left out on a
 * new record, the server taking that session's. The change form carries the value each field was drawn with,
 * under the form's drawn values, the value in force for a row the record leaves to the setting, so only a
 * field typed otherwise is sent and a row left as drawn stays the setting's; and whether the switch was
 * drawn on, so a switch left on sends nothing.
 */
final readonly class TermsForm
{
    /** The form's field of when registration closes, in hours before the start; the API takes it in seconds as `registrationClosesSecondsBefore`. */
    public const string CLOSES = 'registrationClosesHoursBefore';

    /** The form's field of until when a cancel gives back everything, in hours before the start; the API takes it in seconds as `cancelSecondsBefore`. */
    public const string CANCEL = 'cancelHoursBefore';

    /** The cancellation fee after the deadline, in whole percent, as the API names it. */
    public const string FEE = 'cancellationFeePercent';

    /** The form's field of until when a person can change their option, in hours before the start (EVT-43); the API takes it in seconds as `pricingLevelChangeSecondsBefore`. */
    public const string CHANGE = 'pricingLevelChangeHoursBefore';

    /** Whether a person can switch pricing level at all, as the API names it (EVT-44). */
    public const string ALLOWED = 'pricingLevelChangeAllowed';

    /** The drawn value of the switch of pricing level where the record allows none; empty is the setting's. */
    public const string NONE = 'none';

    /** The switch Use the organization's settings: `1` on, `0`, its hidden field, off. */
    public const string FOLLOWS = 'followsOrganizationSettings';

    /** What a person is told of a deadline left empty while the switch is off. */
    public const string NEEDED = 'Enter a number, or use the organization\'s settings.';

    /** The fields typed as a time before the start. */
    private const array TIMES = [self::CLOSES, self::CHANGE, self::CANCEL];

    /** What a person is told of a deadline that is not a whole number while the switch is off. */
    public const string NOT_WHOLE = 'Enter a whole number.';

    /** The fields that follow the organization's settings while the switch is on. */
    public const array FOLLOWED = [self::CLOSES, self::CANCEL, self::FEE];

    /**
     * The values the change form carries as drawn, by field: the hours or the fee's percent as text. A term
     * the record leaves to the setting is the value in force, as the group draws it, so a row left as drawn
     * is not sent and stays the setting's; empty where no terms in force are given. Where the group draws
     * the switch, whether it was drawn on, `1` or `0` ({@see FOLLOWS}), is carried too.
     *
     * @param  ?int  $closes  The hours before the start registration closes.
     * @param  ?int  $cancel  The hours of the full refund.
     * @param  ?int  $fee  The cancellation fee after them, in whole percent.
     * @param  ?TermsInForce  $inForce  The terms in force, drawn in a row the record does not state; null for none.
     * @param  ?bool  $follows  Whether the switch was drawn on; null where the form draws it from elsewhere.
     * @return array<string, string>
     */
    public static function drawn(?int $closes, ?int $cancel, ?int $fee, ?TermsInForce $inForce = null, ?bool $follows = null): array
    {
        $text = static fn (?int $value, string $field): string => ($value ?? $inForce?->values[$field]) === null ? '' : (string) ($value ?? $inForce?->values[$field]);
        $drawn = [self::CLOSES => $text($closes, self::CLOSES), self::CANCEL => $text($cancel, self::CANCEL), self::FEE => $text($fee, self::FEE)];

        return $follows === null ? $drawn : $drawn + [self::FOLLOWS => $follows ? '1' : '0'];
    }

    /**
     * Whether a record follows the organization's settings in every term, as the group draws its switch:
     * none of its deadlines or its fee stated, switching pricing level allowed with no hours of its own, and
     * no materials fee of its own.
     *
     * @param  ?int  $closes  The hours before the start registration closes.
     * @param  ?int  $cancel  The hours of the full refund.
     * @param  ?int  $fee  The cancellation fee after them, in whole percent.
     * @param  ?int  $changeHours  The hours of switching pricing level the record states.
     * @param  ?bool  $changeAllowed  Whether it allows switching; null where the answer left it out, read as allowed.
     * @param  ?bool  $keepsFee  Whether a cancel keeps the materials fee; null for the setting.
     */
    public static function follows(?int $closes, ?int $cancel, ?int $fee, ?int $changeHours, ?bool $changeAllowed, ?bool $keepsFee): bool
    {
        return $closes === null && $cancel === null && $fee === null && $changeHours === null && $changeAllowed !== false && $keepsFee === null;
    }

    /**
     * The value the change form carries as drawn for the switch of pricing level: the hours as text, {@see NONE}
     * where the record allows no switching; where it follows the setting, the setting in force as the group
     * draws it, the hours or {@see NONE}, and empty where no terms in force are given.
     *
     * @param  ?int  $hours  The hours the record states; null for none.
     * @param  ?bool  $allowed  Whether it allows switching; null where the answer left it out, read as allowed.
     * @param  ?TermsInForce  $inForce  The terms in force; null for none.
     */
    public static function changeDrawn(?int $hours, ?bool $allowed, ?TermsInForce $inForce = null): string
    {
        return match (true) {
            $allowed === false => self::NONE,
            $hours !== null => (string) $hours,
            $inForce === null => '',
            default => $inForce->values[self::CHANGE] === null ? self::NONE : (string) $inForce->values[self::CHANGE],
        };
    }

    /**
     * The value the change form carries as drawn for the tick Refund materials fee: `1` kept, `0` refunded;
     * where the record follows the setting, the setting in force, and empty where no terms in force are given.
     *
     * @param  ?bool  $keepsFee  Whether the record's cancel keeps the fee; null for the setting.
     * @param  ?TermsInForce  $inForce  The terms in force; null for none.
     */
    public static function keepsFeeDrawn(?bool $keepsFee, ?TermsInForce $inForce = null): string
    {
        $shown = $keepsFee ?? $inForce?->keepsFee;

        return $shown === null ? '' : ($shown ? '1' : '0');
    }

    /**
     * Whether the change form was drawn with the switch on, so that the switch left on sends nothing.
     *
     * @param  ?array<string, mixed>  $drawn  What the change form carries as drawn; null for a new record.
     */
    private static function drawnFollowing(?array $drawn): bool
    {
        return $drawn !== null && ($drawn[self::FOLLOWS] ?? null) === '1';
    }

    /**
     * What the group sends. With the switch on, the three deadlines that follow the settings are sent as null
     * on a new record, and on a change each drawn with a value is sent as null; the switch of pricing level
     * likewise, with whether it is allowed set back to true ({@see changeToSend()}). With it off, or where the
     * form draws no switch, a new record sends each field typed, and a change each field typed otherwise than
     * drawn, an emptied one as null; with the switch off, each of the three left empty is a fault, but the
     * cancellation fee while the full refund ends at the start, where no row asks it. A field the form did
     * not draw, as one drawn disabled, sends nothing.
     *
     * @param  Request  $request  The form.
     * @param  ?array<string, mixed>  $drawn  What the change form carries as drawn; null for a new record.
     * @param  array<string, string>  $faults  The fields at fault, which a number that cannot be read joins.
     * @param  bool  $optionChange  Whether the switch of pricing level is read: false for a class, whose is its program's.
     * @param  ?bool  $changeAllowed  Set to whether a person can switch pricing level, where that is to be sent; left null otherwise.
     * @return array<string, ?int> Each field to send, by the form's name, a time in seconds.
     */
    public static function toSend(Request $request, ?array $drawn, array &$faults, bool $optionChange = true, ?bool &$changeAllowed = null): array
    {
        $switch = $request->request->get(self::FOLLOWS);
        $follows = $switch === '1';
        $own = $switch === '0';
        $typed = [];
        foreach (self::TIMES as $field) {
            if ($follows || $field === self::CHANGE) {
                continue;
            }
            if (TimeBefore::sent($request, $field)) {
                $hours = TimeBefore::hours($request, $field);
                if (is_string($hours)) {
                    $faults[$field] = $own ? self::NOT_WHOLE : $hours;

                    continue;
                }
                if ($hours === null && $own) {
                    $faults[$field] = self::NEEDED;

                    continue;
                }
                $typed[$field] = $hours;
            }
        }
        if (! $follows && $request->request->has(self::FEE)) {
            $percent = trim(FormInput::text($request, self::FEE));
            if ($percent === '') {
                if ($own && ($typed[self::CANCEL] ?? null) !== 0) {
                    $faults[self::FEE] = self::NEEDED;
                } else {
                    $typed[self::FEE] = null;
                }
            } elseif (preg_match('/^[0-9]{1,3}$/', $percent) === 1 && (int) $percent <= 100) {
                $typed[self::FEE] = (int) $percent;
            } else {
                $faults[self::FEE] = $own ? 'Enter a whole percent from 0 to 100.' : 'Enter a whole percent from 0 to 100, or leave it empty.';
            }
        }
        $send = [];
        foreach ($typed as $field => $value) {
            $was = $drawn === null ? null : ($drawn[$field] ?? null);
            if ($drawn === null ? $value !== null : (! is_string($was) || $was !== ($value === null ? '' : (string) $value))) {
                $send[$field] = $value === null || $field === self::FEE ? $value : $value * TimeBefore::HOUR;
            }
        }
        if ($follows && ! self::drawnFollowing($drawn)) {
            foreach (self::FOLLOWED as $field) {
                $was = $drawn === null ? null : ($drawn[$field] ?? null);
                if ($drawn === null || (is_string($was) && $was !== '')) {
                    $send[$field] = null;
                }
            }
        }
        if ($optionChange) {
            [$hours, $allowed] = self::changeToSend($request, $drawn, $faults, $follows, $own);
            if ($hours !== Omitted::Field) {
                $send[self::CHANGE] = $hours;
            }
            $changeAllowed = $allowed;
        }

        return $send;
    }

    /**
     * What the tick Refund materials fee sends as `keepsMaterialsFee` ({@see PricingLevelForm::KEEPS_FEE}),
     * which the form sends as `1` (kept) or `0` (refunded), and the change form carries as drawn, `1`, `0`, or
     * empty for the setting. With the switch on it follows the organization's setting: null on a new program,
     * since the server takes none sent as null too, and on a change null where the page drew the program's
     * own. With it off, the tick's yes or no: on a new program always, on a change where it differs from what
     * the page drew. A tick drawn disabled, which the form does not send, sends nothing.
     *
     * @param  Request  $request  The form.
     * @param  ?array<string, mixed>  $drawn  What the change form carries as drawn; null for a new record.
     */
    public static function keepsFeeToSend(Request $request, ?array $drawn): bool|Omitted|null
    {
        $was = $drawn === null ? null : ($drawn[PricingLevelForm::KEEPS_FEE] ?? null);
        if ($request->request->get(self::FOLLOWS) === '1') {
            return $drawn === null || (! self::drawnFollowing($drawn) && is_string($was) && $was !== '') ? null : Omitted::Field;
        }
        $now = FormInput::text($request, PricingLevelForm::KEEPS_FEE);
        if (($now !== '1' && $now !== '0') || ($drawn !== null && is_string($was) && $was === $now)) {
            return Omitted::Field;
        }

        return $now === '1';
    }

    /**
     * What the row Switch pricing level sends: with the switch on, it follows the setting, sent as no hours
     * and allowed; with it off, a number is the record's own hours, and empty allows none, sent as not
     * allowed; where no switch is drawn, a number is sent and empty left out. On a change only a value other
     * than the drawn one is sent.
     *
     * @param  Request  $request  The form.
     * @param  ?array<string, mixed>  $drawn  What the change form carries as drawn; null for a new record.
     * @param  array<string, string>  $faults  The fields at fault, which a number that cannot be read joins.
     * @param  bool  $follows  Whether the switch is on.
     * @param  bool  $own  Whether the switch is off.
     * @return array{0: int|Omitted|null, 1: ?bool} The seconds to send, or Omitted, and whether it is allowed, null where that is not sent.
     */
    private static function changeToSend(Request $request, ?array $drawn, array &$faults, bool $follows, bool $own): array
    {
        if ($follows) {
            if (self::drawnFollowing($drawn)) {
                return [Omitted::Field, null];
            }
            $now = '';
        } else {
            if (! TimeBefore::sent($request, self::CHANGE)) {
                return [Omitted::Field, null];
            }
            $hours = TimeBefore::hours($request, self::CHANGE);
            if (is_string($hours)) {
                $faults[self::CHANGE] = $own ? self::NOT_WHOLE : $hours;

                return [Omitted::Field, null];
            }
            if ($hours === null && ! $own && $drawn === null) {
                return [Omitted::Field, null];
            }
            $now = $hours === null ? ($own ? self::NONE : '') : (string) $hours;
        }
        $was = $drawn === null ? null : ($drawn[self::CHANGE] ?? null);
        if ($drawn !== null && (! is_string($was) || $was === $now)) {
            return [Omitted::Field, null];
        }

        return match ($now) {
            '' => [null, true],
            self::NONE => [Omitted::Field, false],
            default => [(int) $now * TimeBefore::HOUR, null],
        };
    }
}
