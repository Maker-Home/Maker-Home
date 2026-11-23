<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Courses;

use App\ApiClient\ChangeCourseRequest;
use App\ApiClient\ChangeCourseRequestInstructorEditableFields;
use App\ApiClient\ChangeCourseRequestMaterialsFee;
use App\ApiClient\ChangeCourseRequestMemberPrice;
use App\ApiClient\ChangeCourseRequestNonmemberPrice;
use App\ApiClient\CreateCourseRequest;
use App\ApiClient\CreateCourseRequestInstructorEditableFields;
use App\ApiClient\CreateCourseRequestMaterialsFee;
use App\ApiClient\CreateCourseRequestMemberPrice;
use App\ApiClient\CreateCourseRequestNonmemberPrice;
use App\ApiClient\EventAccessInput;
use App\ApiClient\InstructorEditableField;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\RosterScope;
use App\Http\Controllers\Admin\Documents\CarriedDocuments;
use App\Support\Admin\Events\EventAccessFields;
use App\Support\Admin\Events\WhoCanComeForm;
use App\Support\Admin\FormInput;
use App\Support\Admin\MoneyAmount;
use App\Support\Events\EditableFieldWords;
use App\Support\Events\RosterTypeWords;
use Illuminate\Http\Request;

/**
 * A course form's fields as the course operations take them (createCourse, changeCourse): its name, text,
 * categories, who can come ({@see WhoCanComeForm}), whether agreements are required, the certifications it grants and those it
 * requires before registering, its roster type, its roster scope and the fields its instructors can edit, and the prices, materials fee, length and seats every class of it takes,
 * saved together. A group of certifications is sent whole, and on a change only where its ticks changed. A price is typed in whole units of the organization's
 * currency, which the form carries as the page drew it from readOrganization ({@see CURRENCY}), and is sent
 * as the minor units the API counts ({@see MoneyAmount}). A field left empty is not set: on a new
 * course it is left out, and on a change it is sent as null, which takes the value away. It is never
 * sent as zero, which is free. The length is typed in minutes and sent in seconds. The roster type is
 * sent only where it was chosen otherwise: on a new course, otherwise than the standard roster it starts
 * on; on a change, otherwise than the page drew. A choice drawn disabled sends nothing, and so is never
 * sent. The roster scope is sent as the roster type is: on a new course otherwise than `registered`, on a
 * change otherwise than the page drew. The fields instructors can edit are a list the form draws as the
 * fields listed ({@see EDITABLE_KEPT}), each with a tick that removes it ({@see EDITABLE_REMOVED}), and
 * the fields not listed, each with a tick that adds it ({@see EDITABLE_ADDED}): the list sent is those kept,
 * in their order, then those added, in the order offered, and it is sent whole, on a new course where it
 * names any, on a change where it is otherwise than the page drew. A list drawn disabled sends nothing. What a class's registrations open ({@see EventAccessFields}) is sent whole as `access`: always on a
 * new course, so one left as it starts opens nothing, 15 minutes either side and outside doors waiting;
 * on a change, only where it differs from what the page drew. On a change, the documents it carries are sent
 * whole, in their order, where the form drew them and they differ from what it drew ({@see CarriedDocuments}).
 *
 * What cannot be sent at all is answered here as the API answers a malformed field, on that field: an
 * amount or a number that cannot be read, a price when the organization's currency could not be read, a
 * description emptied on a change, which the contract does not take. Everything else, the bounds among
 * it, is the API's to judge, in its words.
 *
 * The change form carries, beside each field, the text the page was drawn with, under {@see DRAWN}: only
 * a field typed otherwise is sent, so a save from a page drawn before someone else's change does not put
 * that change back.
 */
final readonly class CourseInput
{
    /** The field under which the change form carries the text its page was drawn with. */
    public const string DRAWN = 'drawn';

    /** The field that holds the organization's currency, as the page drew it. */
    public const string CURRENCY = 'currency';

    /** The three price fields, as the operations name them. */
    public const array PRICES = ['memberPrice', 'nonmemberPrice', 'materialsFee'];

    /** The field the length is typed in, in minutes. */
    public const string LENGTH = 'lengthMinutes';

    /** The operation's field the length is sent as, in seconds, which a refusal names. */
    public const string LENGTH_SENT = 'lengthSeconds';

    /** The field the categories are ticked in. */
    public const string CATEGORIES = 'categoryIds';

    /** The field the certifications it grants are ticked in, drawn only for an admin who may manage certifications. */
    public const string GRANTED = 'grantedCertificationIds';

    /** The field the certifications it requires before registering are ticked in. */
    public const string REQUIRED = 'requiredCertificationIds';

    /** The field the roster type is chosen in, by its key. */
    public const string ROSTER_TYPE = 'rosterType';

    /** The field the roster scope is chosen in, by its value. */
    public const string ROSTER_SCOPE = 'rosterScope';

    /** The operations' field of the fields instructors can edit, which a refusal names and the drawn text is kept under. */
    public const string EDITABLE = 'instructorEditableFields';

    /** The field that carries each field listed as the page drew it, in order, by its token ({@see EditableFieldWords::token()}). */
    public const string EDITABLE_KEPT = 'editableFieldsKept';

    /** The field each field listed is ticked in to remove it, by its token. */
    public const string EDITABLE_REMOVED = 'editableFieldsRemoved';

    /** The field each field not listed is ticked in to add it, by its token. */
    public const string EDITABLE_ADDED = 'editableFieldsAdded';

    /** The field that says the list was drawn to be chosen, so that one drawn disabled sends nothing. */
    public const string EDITABLE_SENT = 'editableFieldsSent';

    /** The field that says whether every class of the course asks the agreements of its place, `1` or `0`. */
    public const string AGREEMENTS = 'agreementsAsked';

    /** Seconds in a minute: the length is typed in minutes. */
    public const int MINUTE = 60;

    /** What a person is told of a field that cannot be sent. */
    private const string NOT_SENT = 'Some of what was entered needs another look.';

    /** The fields typed as text, and sent as they were typed. */
    private const array TEXTS = ['name', 'description'];

    /**
     * @param  Request  $request  The form's request.
     */
    public function __construct(private Request $request) {}

    /**
     * The course to make: what is left empty is left out, so the course does not set it.
     *
     * @return CreateCourseRequest|Refusal Malformed, on the field, for what cannot be sent.
     */
    public function toCreate(): CreateCourseRequest|Refusal
    {
        $read = $this->read(static fn (string $field): bool => true);
        $faults = [];
        $whoCanCome = WhoCanComeForm::read($this->request, $faults);
        if ($read instanceof Refusal || $faults !== []) {
            return $read instanceof Refusal ? $read : self::malformed($faults);
        }
        $access = $this->access(false);
        if ($access instanceof Refusal) {
            return $access;
        }
        $currency = $this->currency();
        $agreements = FormInput::text($this->request, self::AGREEMENTS);
        $rosterType = FormInput::text($this->request, self::ROSTER_TYPE);
        $rosterScope = RosterScope::tryFrom(FormInput::text($this->request, self::ROSTER_SCOPE));
        $editable = $this->editableFields();
        if ($editable instanceof Refusal) {
            return $editable;
        }

        return new CreateCourseRequest(
            $read['name'],
            $read['description'] === '' ? Omitted::Field : $read['description'],
            $read['memberPrice'] === null ? Omitted::Field : new CreateCourseRequestMemberPrice($read['memberPrice'], $currency),
            $read['nonmemberPrice'] === null ? Omitted::Field : new CreateCourseRequestNonmemberPrice($read['nonmemberPrice'], $currency),
            $read['materialsFee'] === null ? Omitted::Field : new CreateCourseRequestMaterialsFee($read['materialsFee'], $currency),
            $read['lengthSeconds'] ?? Omitted::Field,
            $read['seats'] ?? Omitted::Field,
            FormInput::values($this->request, self::CATEGORIES) === [] ? Omitted::Field : FormInput::values($this->request, self::CATEGORIES),
            agreementsAsked: $agreements === '' ? Omitted::Field : $agreements === '1',
            grantedCertificationIds: FormInput::values($this->request, self::GRANTED) === [] ? Omitted::Field : FormInput::values($this->request, self::GRANTED),
            requiredCertificationIds: FormInput::values($this->request, self::REQUIRED) === [] ? Omitted::Field : FormInput::values($this->request, self::REQUIRED),
            whoCanCome: $whoCanCome ?? Omitted::Field,
            rosterType: $rosterType === '' || $rosterType === RosterTypeWords::STANDARD ? Omitted::Field : $rosterType,
            rosterScope: $rosterScope === null || $rosterScope === RosterScope::Registered ? Omitted::Field : $rosterScope,
            instructorEditableFields: $editable === null || $editable === [] ? Omitted::Field : array_map(static fn (array $item): CreateCourseRequestInstructorEditableFields => new CreateCourseRequestInstructorEditableFields($item[0], $item[1] ?? Omitted::Field), $editable),
            access: $access,
        );
    }

    /**
     * The course's fields to change: each one typed otherwise than the page was drawn with, an emptied
     * default sent as null.
     *
     * @return ChangeCourseRequest|Refusal|null Malformed, on the field, for what cannot be sent; null when
     *                                          no field was changed.
     */
    public function toChange(): ChangeCourseRequest|Refusal|null
    {
        $changed = static fn (string $field): bool => true;
        if (is_array($this->request->request->all()[self::DRAWN] ?? null)) {
            $drawn = FormInput::group($this->request, self::DRAWN);
            $changed = function (string $typed) use ($drawn): bool {
                $was = $drawn[$typed] ?? null;

                return ! is_string($was) || self::oneEnding($was) !== self::oneEnding(FormInput::text($this->request, $typed));
            };
        }
        $read = $this->read($changed);
        $faults = [];
        $whoCanCome = WhoCanComeForm::read($this->request, $faults);
        if ($read instanceof Refusal || $faults !== []) {
            return $read instanceof Refusal ? $read : self::malformed($faults);
        }
        $access = $this->access(true);
        if ($access instanceof Refusal) {
            return $access;
        }
        $currency = $this->currency();
        $categories = FormInput::values($this->request, self::CATEGORIES);
        $agreements = FormInput::text($this->request, self::AGREEMENTS);
        $rosterType = FormInput::text($this->request, self::ROSTER_TYPE);
        $rosterScope = RosterScope::tryFrom(FormInput::text($this->request, self::ROSTER_SCOPE));
        $editable = $this->editableFields();
        if ($editable instanceof Refusal) {
            return $editable;
        }
        $editableDrawn = FormInput::group($this->request, self::DRAWN)[self::EDITABLE] ?? null;
        $editableChanged = $editable !== null && (! is_string($editableDrawn) || $editableDrawn !== self::signature($editable));
        $change = new ChangeCourseRequest(
            $changed('name') ? $read['name'] : Omitted::Field,
            $changed('description') ? $read['description'] : Omitted::Field,
            $changed('memberPrice') ? ($read['memberPrice'] === null ? null : new ChangeCourseRequestMemberPrice($read['memberPrice'], $currency)) : Omitted::Field,
            $changed('nonmemberPrice') ? ($read['nonmemberPrice'] === null ? null : new ChangeCourseRequestNonmemberPrice($read['nonmemberPrice'], $currency)) : Omitted::Field,
            $changed('materialsFee') ? ($read['materialsFee'] === null ? null : new ChangeCourseRequestMaterialsFee($read['materialsFee'], $currency)) : Omitted::Field,
            $changed(self::LENGTH) ? $read['lengthSeconds'] : Omitted::Field,
            $changed('seats') ? $read['seats'] : Omitted::Field,
            $this->categoriesChanged($categories) ? $categories : Omitted::Field,
            agreementsAsked: $agreements !== '' && $changed(self::AGREEMENTS) ? $agreements === '1' : Omitted::Field,
            grantedCertificationIds: $this->ticksChanged(self::GRANTED) ? FormInput::values($this->request, self::GRANTED) : Omitted::Field,
            requiredCertificationIds: $this->ticksChanged(self::REQUIRED) ? FormInput::values($this->request, self::REQUIRED) : Omitted::Field,
            whoCanCome: $whoCanCome !== null && WhoCanComeForm::changed($this->request, $whoCanCome) ? $whoCanCome : Omitted::Field,
            rosterType: $rosterType !== '' && $changed(self::ROSTER_TYPE) ? $rosterType : Omitted::Field,
            rosterScope: $rosterScope !== null && $changed(self::ROSTER_SCOPE) ? $rosterScope : Omitted::Field,
            instructorEditableFields: $editable !== null && $editableChanged ? array_map(static fn (array $item): ChangeCourseRequestInstructorEditableFields => new ChangeCourseRequestInstructorEditableFields($item[0], $item[1] ?? Omitted::Field), $editable) : Omitted::Field,
            access: $access,
            documentIds: CarriedDocuments::toSend($this->request) ?? Omitted::Field,
        );

        return $change->toArray() === [] ? null : $change;
    }

    /**
     * What a class's registrations open, as the form's Access fieldset sends it, whole; left out where the
     * form did not draw it, and on a change where it is what the page drew.
     *
     * @param  bool  $change  Whether this is a change, which sends it only where it differs.
     * @return EventAccessInput|Omitted|Refusal Malformed, on the field, for a window that is not a whole number of minutes.
     */
    private function access(bool $change): EventAccessInput|Omitted|Refusal
    {
        if (! EventAccessFields::drawn($this->request)) {
            return Omitted::Field;
        }
        $read = EventAccessFields::read($this->request, EventAccessFields::GROUP.'.');
        if ($read instanceof Refusal) {
            return $read;
        }
        $drawn = FormInput::group($this->request, EventAccessFields::GROUP)[EventAccessFields::DRAWN] ?? null;

        return $change && is_string($drawn) && $drawn === EventAccessFields::signature($read) ? Omitted::Field : EventAccessFields::toInput($read);
    }

    /**
     * The fields instructors can edit, as the form chose them: those listed and not ticked to remove, in
     * their order, then those ticked to add, in the order offered, each once.
     *
     * @return list<array{0: InstructorEditableField, 1: ?string}>|Refusal|null Each field and, for one of
     *                                                                          the organization's, its key; null where the
     *                                                                          form drew the list disabled; malformed, on
     *                                                                          the list, for a token that names no field.
     */
    private function editableFields(): array|Refusal|null
    {
        if (FormInput::text($this->request, self::EDITABLE_SENT) !== '1') {
            return null;
        }
        $removed = FormInput::values($this->request, self::EDITABLE_REMOVED);
        $tokens = [];
        foreach ([...array_diff(FormInput::values($this->request, self::EDITABLE_KEPT), $removed), ...FormInput::values($this->request, self::EDITABLE_ADDED)] as $token) {
            $tokens[$token] = true;
        }
        $fields = [];
        foreach (array_keys($tokens) as $token) {
            $field = EditableFieldWords::fromToken((string) $token);
            if ($field === null) {
                return self::malformed([self::EDITABLE => 'Choose a field from the list.']);
            }
            $fields[] = $field;
        }

        return $fields;
    }

    /**
     * The text a list of fields instructors can edit is drawn with, beside the form, to tell a change.
     *
     * @param  list<array{0: InstructorEditableField, 1: ?string}>  $fields  The fields, in order.
     */
    public static function signature(array $fields): string
    {
        return implode(' ', array_map(static fn (array $field): string => EditableFieldWords::tokenOf($field[0], $field[1]), $fields));
    }

    /**
     * Whether the categories ticked are other than the page drew; where the page drew none, whether any
     * is ticked.
     *
     * @param  list<string>  $ticked  The categories ticked.
     */
    private function categoriesChanged(array $ticked): bool
    {
        $drawn = FormInput::group($this->request, self::DRAWN)[self::CATEGORIES] ?? null;
        if (! is_string($drawn)) {
            return $ticked !== [];
        }
        $was = array_values(array_filter(explode(' ', $drawn), static fn (string $id): bool => $id !== ''));
        sort($was);
        sort($ticked);

        return $was !== $ticked;
    }

    /**
     * Whether the certifications ticked in a group are other than the page drew. A group the page did not
     * draw, as the grants for an admin who may not manage certifications, is never sent.
     *
     * @param  string  $field  The group's field.
     */
    private function ticksChanged(string $field): bool
    {
        $drawn = FormInput::group($this->request, self::DRAWN)[$field] ?? null;
        if (! is_string($drawn)) {
            return false;
        }
        $was = array_values(array_filter(explode(' ', $drawn), static fn (string $id): bool => $id !== ''));
        $ticked = FormInput::values($this->request, $field);
        sort($was);
        sort($ticked);

        return $was !== $ticked;
    }

    /**
     * Every field of the course form, read as the operations take them: a price in minor units, the
     * length in seconds, and null for each default left empty.
     *
     * @param  \Closure(string): bool  $sent  Whether a field, by its name as typed, is to be sent: a field that
     *                                        is not is not judged, so a price drawn and left as it was is
     *                                        never refused for want of the currency.
     * @return array{name: string, description: string, memberPrice: ?int, nonmemberPrice: ?int, materialsFee: ?int, lengthSeconds: ?int, seats: ?int}|Refusal
     */
    private function read(\Closure $sent): array|Refusal
    {
        $faults = [];
        $read = [];
        foreach (self::TEXTS as $field) {
            $read[$field] = FormInput::text($this->request, $field);
        }
        $currency = $this->currency();
        foreach (self::PRICES as $field) {
            $typed = trim(FormInput::text($this->request, $field));
            $read[$field] = null;
            if ($typed === '' || ! $sent($field)) {
                continue;
            }
            if ($currency === '') {
                $faults[$field] = 'The organization\'s currency could not be read, so a price cannot be sent now. Try again in a moment.';

                continue;
            }
            $read[$field] = MoneyAmount::minorUnits($typed, $currency);
            if ($read[$field] === null) {
                $decimals = MoneyAmount::decimals($currency);
                $faults[$field] = $decimals === 0 ? 'Enter a whole amount, or leave it empty.' : 'Enter an amount, with at most '.$decimals.' decimal places, or leave it empty.';
            }
        }
        $minutes = $this->whole(self::LENGTH, self::LENGTH_SENT, 'Enter a whole number of minutes, or leave it empty.', $faults);
        $read[self::LENGTH_SENT] = $minutes === null ? null : $minutes * self::MINUTE;
        $read['seats'] = $this->whole('seats', 'seats', 'Enter a whole number, or leave it empty.', $faults);
        if ($faults !== []) {
            return self::malformed($faults);
        }

        /** @var array{name: string, description: string, memberPrice: ?int, nonmemberPrice: ?int, materialsFee: ?int, lengthSeconds: ?int, seats: ?int} $read Every field was read above. */
        return $read;
    }

    /**
     * A field typed as a whole number, of at most nine digits so that the minutes of a length still count
     * in seconds; the API judges its bounds.
     *
     * @param  string  $field  The field as typed.
     * @param  string  $sent  The operation's field it is sent as, which a fault names.
     * @param  string  $sentence  What a person is told when it is not one.
     * @param  array<string, string>  $faults  The fields at fault, which this one joins when it is not one.
     * @return ?int Null for a field left empty, or not a whole number.
     */
    private function whole(string $field, string $sent, string $sentence, array &$faults): ?int
    {
        $typed = trim(FormInput::text($this->request, $field));
        if ($typed === '') {
            return null;
        }
        if (preg_match('/^-?[0-9]{1,9}$/', $typed) !== 1) {
            $faults[$sent] = $sentence;

            return null;
        }

        return (int) $typed;
    }

    /**
     * The organization's currency, as the page that drew the form read it.
     *
     * @return string Empty when the page could not read it.
     */
    private function currency(): string
    {
        return strtoupper(trim(FormInput::text($this->request, self::CURRENCY)));
    }

    /**
     * Text with every line ended alike, since a browser sends a box's lines ended otherwise than a page
     * drew them.
     *
     * @param  string  $text  The text.
     */
    private static function oneEnding(string $text): string
    {
        return str_replace(["\r\n", "\r"], "\n", $text);
    }

    /**
     * What cannot be sent, as the API answers a malformed field.
     *
     * @param  array<string, string>  $faults  Each field at fault.
     */
    private static function malformed(array $faults): Refusal
    {
        return new Refusal(new RefusalError(RefusalCode::Malformed->value, self::NOT_SENT, 'The frontend could not send a field: an amount or a number it cannot read, a price with no currency, an emptied description or a line with no choice.', $faults, null, null, null, null, null, null, null, null, null, null, null, null));
    }
}
