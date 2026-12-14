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
 * 0 to 100, sent as typed. The change of option is a course's and a general event's alone, and empty is
 * none, never a setting. The switch Use the organization's settings ({@see FOLLOWS}) heads the group: on,
 * the three deadlines that have a setting follow it, so a new record is sent null for each, since one left
 * out would take the settings' values, or its course's, as its own, and on a change each the record held is
 * sent as null;
 * off, each of the three is the record's own and must be typed. Where the form draws no switch, as on an
 * event started from another, a field left empty is left out on a new record, the server taking that
 * event's, and is sent as null on a change. The change form carries the hours each field was drawn with,
 * under the form's drawn values, so only a field typed otherwise is sent.
 */
final readonly class TermsForm
{
    /** When registration closes, in hours before the start, as the API names it. */
    public const string CLOSES = 'registrationClosesHoursBefore';

    /** Until when a cancel gives back everything, in hours before the start. */
    public const string CANCEL = 'cancelHoursBefore';

    /** The cancellation fee after the deadline, in whole percent, as the API names it. */
    public const string FEE = 'cancellationFeePercent';

    /** Until when a person can change their option, in hours before the start (EVT-43). */
    public const string CHANGE = 'pricingLevelChangeHoursBefore';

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
     * The values the change form carries as drawn, by field: the hours or the fee's percent as text, empty
     * for the setting.
     *
     * @param  ?int  $closes  The hours before the start registration closes.
     * @param  ?int  $cancel  The hours of the full refund.
     * @param  ?int  $fee  The cancellation fee after them, in whole percent.
     * @return array<string, string>
     */
    public static function drawn(?int $closes, ?int $cancel, ?int $fee): array
    {
        $text = static fn (?int $value): string => $value === null ? '' : (string) $value;

        return [self::CLOSES => $text($closes), self::CANCEL => $text($cancel), self::FEE => $text($fee)];
    }

    /**
     * What the group sends. With the switch on, the three deadlines that follow the settings are sent as null
     * on a new record, and on a change each drawn with a value is sent as null. With it off, or where the form
     * draws no switch, a new record sends each field typed, and a change each field typed otherwise than
     * drawn, an emptied one as null; with the switch off, each of the three left empty is a fault, but the
     * cancellation fee while the full refund ends at the start, where no row asks it. A field the form did
     * not draw, as one drawn disabled, sends nothing.
     *
     * @param  Request  $request  The form.
     * @param  ?array<string, mixed>  $drawn  What the change form carries as drawn; null for a new record.
     * @param  array<string, string>  $faults  The fields at fault, which a number that cannot be read joins.
     * @param  bool  $optionChange  Whether the change of option is read: false for a class, whose is its course's.
     * @return array<string, ?int> Each field to send, by the API's name.
     */
    public static function toSend(Request $request, ?array $drawn, array &$faults, bool $optionChange = true): array
    {
        $switch = $request->request->get(self::FOLLOWS);
        $follows = $switch === '1';
        $own = $switch === '0';
        $typed = [];
        foreach (self::TIMES as $field) {
            if ($follows && $field !== self::CHANGE) {
                continue;
            }
            if (($optionChange || $field !== self::CHANGE) && TimeBefore::sent($request, $field)) {
                $hours = TimeBefore::hours($request, $field);
                if (is_string($hours)) {
                    $faults[$field] = $own && $field !== self::CHANGE ? self::NOT_WHOLE : $hours;

                    continue;
                }
                if ($hours === null && $own && $field !== self::CHANGE) {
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
                $send[$field] = $value;
            }
        }
        if ($follows) {
            foreach (self::FOLLOWED as $field) {
                $was = $drawn === null ? null : ($drawn[$field] ?? null);
                if ($drawn === null || (is_string($was) && $was !== '')) {
                    $send[$field] = null;
                }
            }
        }

        return $send;
    }
}
