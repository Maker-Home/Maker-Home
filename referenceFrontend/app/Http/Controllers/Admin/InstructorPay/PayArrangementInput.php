<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\EventPayArrangement;
use App\ApiClient\FlatPayPer;
use App\ApiClient\Omitted;
use App\ApiClient\PaidHours;
use App\ApiClient\PayArrangement;
use App\ApiClient\PayArrangementType;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\SetCoursePayArrangementRequest;
use App\ApiClient\SetCoursePayArrangementRequestAmount;
use App\ApiClient\SetEventPayArrangementRequest;
use App\ApiClient\SetEventPayArrangementRequestAmount;
use App\ApiClient\SetEventPayArrangementRequestShares;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Support\Admin\FormInput;
use App\Support\Admin\MoneyAmount;
use Illuminate\Http\Request;

/**
 * The group Instructor pay of a course's page and of a class's page (docs/design.md INS-3), as drawn
 * (admin/instructorPay/fields.blade.php) and as sent. Its fields are sent under {@see GROUP} (`pay[type]`),
 * so that none meets a field of the record's own. Each type with an amount has a field of its own
 * (`flatAmount`, `hourlyAmount`, `perAttendeeAmount`), so that with script off every field is drawn, and
 * only the chosen type's fields are read and sent. An amount is typed in whole units of the organization's
 * currency, which the group carries as the page drew it ({@see MoneyForms::CURRENCY}). On a class the group
 * opens with From the course ({@see FROM_COURSE}), ticked while the class follows its course, and, for a
 * class taught by more than one, it asks each instructor's percent (`shares[personId]`).
 *
 * The group carries the signature of what it drew ({@see DRAWN}), so a save sends the arrangement only
 * where it was changed ({@see changed()}): the chosen type's fields, the percents and From the course, and
 * nothing a type not chosen holds. A field that cannot be read is a fault on its field (`pay.amount`,
 * `pay.percent`), and nothing is sent; the API judges the bounds. A refusal of the API names its fields as
 * the operation does, and {@see onItsFields()} puts them on the group's.
 */
final readonly class PayArrangementInput
{
    /** The name the group's fields are sent under. */
    public const string GROUP = 'pay';

    /** The group's field that carries the signature of what it drew. */
    public const string DRAWN = 'drawn';

    /** The group's box From the course, on a class. */
    public const string FROM_COURSE = 'fromCourse';

    /** The group's field of each instructor's percent, by their id. */
    public const string SHARES = 'shares';

    /** The field of each type's amount. */
    public const array AMOUNTS = ['flat' => 'flatAmount', 'hourly' => 'hourlyAmount', 'perAttendee' => 'perAttendeeAmount'];

    /** What the percents are told where one is not a whole number. */
    public const string SHARES_FAULT = 'Enter a whole percent for each instructor.';

    /** The fields each type sends beside its amount. */
    private const array TYPE_FIELDS = ['flat' => ['per'], 'hourly' => ['hours'], 'perAttendee' => [], 'feePercent' => ['percent', 'materialsFeeCounts'], 'none' => []];

    /**
     * @param  array<array-key, mixed>  $group  The group as it was sent.
     * @param  ?PayArrangementType  $type  The type chosen; null where none could be read.
     * @param  ?int  $amount  The amount in minor units, for a type that takes one.
     * @param  ?FlatPayPer  $per  What a flat fee is for.
     * @param  ?PaidHours  $hours  Which hours are paid.
     * @param  ?int  $percent  The percent of the fees.
     * @param  ?bool  $materialsFeeCounts  Whether the materials fee is counted, for a percent of the fees.
     * @param  string  $currency  The currency the amount was typed in.
     * @param  ?list<SetEventPayArrangementRequestShares>  $shares  Each instructor's percent, where more than one was drawn; empty where none or one was; null where one is not a whole number.
     * @param  bool  $fromCourse  Whether From the course is ticked.
     * @param  array<string, string>  $faults  Each field that cannot be sent, as the form names it, and what is wrong.
     */
    private function __construct(
        private array $group,
        public ?PayArrangementType $type,
        public ?int $amount,
        public ?FlatPayPer $per,
        public ?PaidHours $hours,
        public ?int $percent,
        public ?bool $materialsFeeCounts,
        public string $currency,
        public ?array $shares,
        public bool $fromCourse,
        public array $faults,
    ) {}

    /**
     * Whether the form sent the group: it is not drawn for a person not given the arrangement, nor where it
     * cannot change, and none of its fields is sent where it is drawn disabled.
     *
     * @param  Request  $request  The form.
     */
    public static function sent(Request $request): bool
    {
        return is_string(FormInput::group($request, self::GROUP)[self::DRAWN] ?? null);
    }

    /**
     * The group as sent. A course has no From the course, so on a course a box sent anyway is not read.
     *
     * @param  Request  $request  The form.
     * @param  bool  $ofAClass  Whether the group is a class's, which may follow its course.
     */
    public static function from(Request $request, bool $ofAClass): self
    {
        $group = FormInput::group($request, self::GROUP);
        if (! $ofAClass) {
            unset($group[self::FROM_COURSE]);
        }
        $text = static fn (string $field): string => is_string($group[$field] ?? null) ? $group[$field] : '';
        $typedCurrency = strtoupper($text(MoneyForms::CURRENCY));
        // A group that names no currency names none here either, and the API refuses its amount.
        $currency = preg_match('/^[A-Z]{3}$/', $typedCurrency) === 1 ? $typedCurrency : '';
        $faults = [];
        $type = PayArrangementType::tryFrom($text('type'));
        $typeName = $type->value ?? '';
        $amount = null;
        if (isset(self::AMOUNTS[$typeName])) {
            $typed = trim($text(self::AMOUNTS[$typeName]));
            $amount = $typed === '' ? null : MoneyAmount::minorUnits($typed, $currency);
            if ($amount === null) {
                $decimals = MoneyAmount::decimals($currency);
                $faults[self::GROUP.'.amount'] = $decimals === 0 ? 'Enter a whole amount.' : 'Enter an amount, such as 25.00, with at most '.$decimals.' decimal places.';
            }
        }
        $per = $type === PayArrangementType::Flat ? FlatPayPer::tryFrom($text('per')) : null;
        $hours = $type === PayArrangementType::Hourly ? PaidHours::tryFrom($text('hours')) : null;
        $percent = $type === PayArrangementType::FeePercent ? FormInput::wholeNumberOf(trim($text('percent'))) : null;
        $shares = self::sharesOf($group);
        $faults += array_filter([
            self::GROUP.'.type' => $type === null ? 'Choose a type.' : null,
            self::GROUP.'.per' => $type === PayArrangementType::Flat && $per === null ? 'Choose what it is paid for.' : null,
            self::GROUP.'.hours' => $type === PayArrangementType::Hourly && $hours === null ? 'Choose which hours are paid.' : null,
            self::GROUP.'.percent' => $type === PayArrangementType::FeePercent && $percent === null ? 'Enter a whole percent from 1 to 100.' : null,
            self::GROUP.'.'.self::SHARES => $shares === null ? self::SHARES_FAULT : null,
        ]);

        return new self(
            $group,
            $type,
            $amount,
            $per,
            $hours,
            $percent,
            $type === PayArrangementType::FeePercent ? $text('materialsFeeCounts') === '1' : null,
            $currency,
            $shares,
            $text(self::FROM_COURSE) === '1',
            $faults,
        );
    }

    /**
     * Whether what was sent differs from what the group drew, by their signatures.
     */
    public function changed(): bool
    {
        $drawn = $this->group[self::DRAWN] ?? null;

        return ! is_string($drawn) || $drawn !== self::signature($this->values());
    }

    /**
     * Where a field cannot be sent: the refusal that stops the save before anything is sent, `invalidArgument`
     * on each field at fault. Null where the group can be sent, and where From the course is ticked, which
     * sends none of its fields.
     */
    public function unsendable(): ?Refusal
    {
        if ($this->fromCourse || $this->faults === []) {
            return null;
        }

        return new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, MoneyForms::NOT_SENT, 'The frontend could not send a field of the instructor pay: an amount or a percent it cannot read, or no type.', $this->faults, null, null, null, null, null, null, null, null, null, null, null, null));
    }

    /**
     * What setCoursePayArrangement sends: the chosen type and its fields alone. Called only where the
     * group can be sent ({@see unsendable()}), where a type was read.
     */
    public function toCourse(): SetCoursePayArrangementRequest
    {
        return new SetCoursePayArrangementRequest(
            $this->type ?? PayArrangementType::None,
            $this->amount === null ? Omitted::Field : new SetCoursePayArrangementRequestAmount($this->amount, $this->currency),
            $this->per ?? Omitted::Field,
            $this->hours ?? Omitted::Field,
            $this->percent ?? Omitted::Field,
            $this->materialsFeeCounts ?? Omitted::Field,
        );
    }

    /**
     * What setEventPayArrangement sends: the chosen type and its fields alone, and each instructor's
     * percent where more than one was drawn. Called only where the group can be sent ({@see unsendable()}).
     */
    public function toEvent(): SetEventPayArrangementRequest
    {
        return new SetEventPayArrangementRequest(
            $this->type ?? PayArrangementType::None,
            $this->amount === null ? Omitted::Field : new SetEventPayArrangementRequestAmount($this->amount, $this->currency),
            $this->per ?? Omitted::Field,
            $this->hours ?? Omitted::Field,
            $this->percent ?? Omitted::Field,
            $this->materialsFeeCounts ?? Omitted::Field,
            $this->shares === null || $this->shares === [] ? Omitted::Field : $this->shares,
        );
    }

    /**
     * What the group's fields hold when it opens: the arrangement in force, and a flat fee for the class
     * where nothing is set.
     *
     * @param  PayArrangement|EventPayArrangement|null  $arrangement  The arrangement, as the API answered it; null where it was not given.
     * @return array{type: string, flatAmount: string, hourlyAmount: string, perAttendeeAmount: string, per: string, hours: string, percent: string, materialsFeeCounts: bool}
     */
    public static function drawn(PayArrangement|EventPayArrangement|null $arrangement): array
    {
        $type = $arrangement?->type;
        $typeName = $type instanceof PayArrangementType ? $type->value : PayArrangementType::Flat->value;
        $drawn = [
            'type' => $typeName,
            'flatAmount' => '',
            'hourlyAmount' => '',
            'perAttendeeAmount' => '',
            'per' => $arrangement?->per instanceof FlatPayPer ? $arrangement->per->value : FlatPayPer::ClassValue->value,
            'hours' => $arrangement?->hours instanceof PaidHours ? $arrangement->hours->value : PaidHours::Scheduled->value,
            'percent' => $arrangement?->percent === null ? '' : (string) $arrangement->percent,
            'materialsFeeCounts' => $arrangement?->materialsFeeCounts === true,
        ];
        $amount = $arrangement?->amount;
        if ($amount !== null && isset(self::AMOUNTS[$typeName])) {
            $drawn[self::AMOUNTS[$typeName]] = MoneyAmount::typed($amount->amount, $amount->currency);
        }

        return $drawn;
    }

    /**
     * The signature of what the group drew, which it carries ({@see DRAWN}).
     *
     * @param  array{type: string, flatAmount: string, hourlyAmount: string, perAttendeeAmount: string, per: string, hours: string, percent: string, materialsFeeCounts: bool}  $drawn  Its fields ({@see drawn()}).
     * @param  list<array{personId: string, name: string, percent: string}>  $shares  Each instructor's percent drawn; empty where none is.
     * @param  bool  $fromCourse  Whether From the course is drawn ticked.
     */
    public static function drawnSignature(array $drawn, array $shares, bool $fromCourse): string
    {
        $values = [...$drawn, 'materialsFeeCounts' => $drawn['materialsFeeCounts'] ? '1' : '', self::FROM_COURSE => $fromCourse ? '1' : ''];
        $percents = [];
        foreach ($shares as $share) {
            $percents[$share['personId']] = $share['percent'];
        }
        $values[self::SHARES] = $percents;

        return self::signature($values);
    }

    /**
     * A refusal of the pay operation, its fields put on the group's (`amount` as `pay.amount`).
     *
     * @param  Refusal  $refusal  The API's refusal.
     */
    public static function onItsFields(Refusal $refusal): Refusal
    {
        $error = $refusal->error;
        $fields = [];
        foreach ($error->fields as $field => $words) {
            $fields[self::GROUP.'.'.$field] = $words;
        }

        return new Refusal(new RefusalError($error->code, $error->message, $error->devMessage, $fields, $error->permission, $error->audience, $error->certifications,
            $error->checkIn, $error->linked, $error->changeRequest, $error->seatFree, $error->reason, $error->total, $error->registrations, $error->blockedUntil, $error->opensAt));
    }

    /**
     * The group's fields as sent, each as text, the percents by person.
     *
     * @return array<string, mixed>
     */
    private function values(): array
    {
        $values = [];
        foreach ([self::FROM_COURSE, 'type', 'per', 'hours', 'percent', 'materialsFeeCounts', ...array_values(self::AMOUNTS)] as $field) {
            $values[$field] = is_string($this->group[$field] ?? null) ? $this->group[$field] : '';
        }
        $percents = [];
        $typed = $this->group[self::SHARES] ?? [];
        foreach (is_array($typed) ? $typed : [] as $personId => $percent) {
            $percents[(string) $personId] = is_string($percent) ? $percent : '';
        }
        $values[self::SHARES] = $percents;

        return $values;
    }

    /**
     * The signature of the group's values: From the course alone where it is ticked; otherwise the type,
     * the fields that type sends, and each instructor's percent, each trimmed. A field of a type not chosen
     * is no part of it, so typing in one changes nothing.
     *
     * @param  array<string, mixed>  $values  The fields, each as text, the percents by person.
     */
    private static function signature(array $values): string
    {
        $text = static fn (string $field): string => is_string($values[$field] ?? null) ? trim($values[$field]) : '';
        if ($text(self::FROM_COURSE) === '1') {
            return self::FROM_COURSE;
        }
        $type = $text('type');
        $parts = [$type];
        if (isset(self::AMOUNTS[$type])) {
            $parts[] = $text(self::AMOUNTS[$type]);
        }
        foreach (self::TYPE_FIELDS[$type] ?? [] as $field) {
            $parts[] = $field === 'materialsFeeCounts' ? ($text($field) === '1' ? '1' : '') : $text($field);
        }
        $shares = is_array($values[self::SHARES] ?? null) ? $values[self::SHARES] : [];
        ksort($shares);
        foreach ($shares as $personId => $percent) {
            $parts[] = $personId.':'.(is_string($percent) ? trim($percent) : '');
        }

        return implode('|', $parts);
    }

    /**
     * Each instructor's percent, where the group draws one for each of more than one.
     *
     * @param  array<array-key, mixed>  $group  The group as sent.
     * @return ?list<SetEventPayArrangementRequestShares> Empty where it sent no percents, or one alone; null where one is not a whole number.
     */
    private static function sharesOf(array $group): ?array
    {
        $typed = $group[self::SHARES] ?? [];
        if (! is_array($typed) || count($typed) < 2) {
            return [];
        }
        $shares = [];
        foreach ($typed as $personId => $percent) {
            $whole = is_string($percent) ? FormInput::wholeNumberOf(trim($percent)) : null;
            if ($whole === null) {
                return null;
            }
            $shares[] = new SetEventPayArrangementRequestShares((string) $personId, $whole);
        }

        return $shares;
    }
}
