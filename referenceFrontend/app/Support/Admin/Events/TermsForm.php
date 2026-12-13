<?php

declare(strict_types=1);

namespace App\Support\Admin\Events;

use App\Support\Admin\FormInput;
use App\Support\Kit\TimeBefore;
use Illuminate\Http\Request;

/**
 * The group Registration and cancellation of a course's form and an event's (docs/design.md EVT-1, EVT-3,
 * EVT-7, EVT-43; admin/shared/termsFields.blade.php): when registration closes, until when a person can
 * switch pricing level and until when a cancel gives back everything, each a time before the start
 * (<x-time-before>) sent as whole hours, and the cancellation fee after that deadline, a whole percent from
 * 0 to 100, which is the API's share given back read the other way round: the form draws 100 less the
 * share as the fee ({@see FEE}), and sends 100 less the fee typed as `refundPercentAfter`. The change
 * of option is a course's and a general event's alone, and empty is none, never a setting. A field left empty is the organization's setting: on a new record it is left
 * out, so the server fills it, a class from its course's; on a change it is sent as null. The change form
 * carries the hours each field was drawn with, under the form's drawn values, so only a field typed
 * otherwise is sent.
 */
final readonly class TermsForm
{
    /** When registration closes, in hours before the start, as the API names it. */
    public const string CLOSES = 'registrationClosesHoursBefore';

    /** Until when a cancel gives back everything, in hours before the start. */
    public const string CANCEL = 'cancelHoursBefore';

    /** The share given back after that, in whole percent, as the API names it; a refusal of it marks the fee's field. */
    public const string REFUND = 'refundPercentAfter';

    /** The form's field of the cancellation fee after the deadline, in whole percent: 100 less {@see REFUND}. */
    public const string FEE = 'cancellationFeePercentAfter';

    /** Until when a person can change their option, in hours before the start (EVT-43). */
    public const string CHANGE = 'pricingLevelChangeHoursBefore';

    /** The fields typed as a time before the start. */
    private const array TIMES = [self::CLOSES, self::CHANGE, self::CANCEL];

    /**
     * The values the change form carries as drawn, by field: the hours or the fee's percent as text, empty
     * for the setting.
     *
     * @param  ?int  $closes  The hours before the start registration closes.
     * @param  ?int  $cancel  The hours of the full refund.
     * @param  ?int  $refund  The share given back after them, as the API holds it.
     * @return array<string, string>
     */
    public static function drawn(?int $closes, ?int $cancel, ?int $refund): array
    {
        $text = static fn (?int $value): string => $value === null ? '' : (string) $value;

        return [self::CLOSES => $text($closes), self::CANCEL => $text($cancel), self::FEE => $text(self::feeOf($refund))];
    }

    /**
     * The cancellation fee after the deadline that a share given back stands for: 100 less the share.
     *
     * @param  ?int  $refund  The share given back, in whole percent; null for the setting.
     * @return ?int The fee in whole percent, 0 to 100; null for the setting.
     */
    public static function feeOf(?int $refund): ?int
    {
        return $refund === null ? null : 100 - max(0, min(100, $refund));
    }

    /**
     * What the group sends: on a new record each field typed, and on a change each field typed otherwise
     * than drawn, an emptied one as null; the fee as the share given back, 100 less it. A field the form did not draw, as one drawn disabled, sends nothing.
     *
     * @param  Request  $request  The form.
     * @param  ?array<string, mixed>  $drawn  What the change form carries as drawn; null for a new record.
     * @param  array<string, string>  $faults  The fields at fault, which a number that cannot be read joins.
     * @param  bool  $optionChange  Whether the change of option is read: false for a class, whose is its course's.
     * @return array<string, ?int> Each field to send, by the API's name.
     */
    public static function toSend(Request $request, ?array $drawn, array &$faults, bool $optionChange = true): array
    {
        $typed = [];
        foreach (self::TIMES as $field) {
            if (($optionChange || $field !== self::CHANGE) && TimeBefore::sent($request, $field)) {
                $hours = TimeBefore::hours($request, $field);
                if (is_string($hours)) {
                    $faults[$field] = $hours;

                    continue;
                }
                $typed[$field] = $hours;
            }
        }
        if ($request->request->has(self::FEE)) {
            $percent = trim(FormInput::text($request, self::FEE));
            if ($percent === '') {
                $typed[self::FEE] = null;
            } elseif (preg_match('/^[0-9]{1,3}$/', $percent) === 1 && (int) $percent <= 100) {
                $typed[self::FEE] = (int) $percent;
            } else {
                $faults[self::REFUND] = 'Enter a whole percent from 0 to 100, or leave it empty.';
            }
        }
        $send = [];
        foreach ($typed as $field => $value) {
            $was = $drawn === null ? null : ($drawn[$field] ?? null);
            if ($drawn === null ? $value !== null : (! is_string($was) || $was !== ($value === null ? '' : (string) $value))) {
                $send[$field === self::FEE ? self::REFUND : $field] = $field === self::FEE && $value !== null ? 100 - $value : $value;
            }
        }

        return $send;
    }
}
