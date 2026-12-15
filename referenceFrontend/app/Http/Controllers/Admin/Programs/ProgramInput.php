<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Programs;

use App\ApiClient\ChangeProgramRequest;
use App\ApiClient\ChangeProgramRequestInstructorEditableFields;
use App\ApiClient\CreateProgramRequest;
use App\ApiClient\CreateProgramRequestInstructorEditableFields;
use App\ApiClient\InstructorEditableField;
use App\ApiClient\Omitted;
use App\ApiClient\ProgramType;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\RosterScope;
use App\ApiClient\SessionAccessInput;
use App\ApiClient\SessionRegistration;
use App\Http\Controllers\Admin\Documents\CarriedDocuments;
use App\Http\Controllers\Admin\Store\ListedItemsChoice;
use App\Support\Admin\FormInput;
use App\Support\Admin\Sessions\PricingLevelForm;
use App\Support\Admin\Sessions\SessionAccessFields;
use App\Support\Admin\Sessions\TermsForm;
use App\Support\Admin\Sessions\WhoCanComeForm;
use App\Support\Sessions\EditableFieldWords;
use App\Support\Sessions\RosterTypeWords;
use Illuminate\Http\Request;

/**
 * A program form's fields as the program operations take them (createProgram, changeProgram): its name, text,
 * categories, who can come ({@see WhoCanComeForm}), the certifications it grants and those it
 * requires before registering, its roster type, its roster scope and the fields its instructors can edit, and the pricing levels ({@see PricingLevelForm}), length and seats every class of it takes,
 * saved together. A group of certifications is sent whole, and on a change only where its ticks changed. A price is typed in whole units of the organization's
 * currency, which the form carries as the page drew it from readOrganization ({@see CURRENCY}), and is sent
 * as the minor units the API counts ({@see MoneyAmount}). A field left empty is not set: on a new
 * program it is left out, and on a change it is sent as null, which takes the value away. It is never
 * sent as zero, which is free. The length is typed in minutes and sent in seconds. The roster type is
 * sent only where it was chosen otherwise: on a new program, otherwise than the standard roster it starts
 * on; on a change, otherwise than the page drew. A choice drawn disabled sends nothing, and so is never
 * sent. The roster scope is sent as the roster type is: on a new program otherwise than `registered`, on a
 * change otherwise than the page drew. The fields instructors can edit are a line of pills, each field's
 * token sent under {@see EDITABLE}: the list sent is the pills, in their order, and it is sent whole, on a
 * new program where it names any, on a change where it is otherwise than the page drew. A list drawn disabled sends nothing. What a class's registrations open ({@see SessionAccessFields}) is sent whole as `access`: always on a
 * new program, so one left as it starts opens nothing, 15 minutes either side and outside doors waiting;
 * on a change, only where it differs from what the page drew. The documents it carries are sent whole, in
 * their order, where the form drew them and they differ from what it drew, which on a new program is none
 * ({@see CarriedDocuments}), and so are the Store items it lists ({@see ListedItemsChoice}). Whether its
 * classes ask for a review is the group Reviews, headed by its own Use the organization's settings
 * ({@see REVIEWS_FOLLOWS}): on, a new program leaves it out and a change sends null where the record stated its
 * own; off, the switch's yes or no is sent, on a new program always and on a change where it differs from
 * what the page drew. The terms each new class of it starts with
 * are read by {@see TermsForm}, the switch of pricing level and the tick Refund materials fee among them: on a
 * new program those typed, on a change those typed otherwise, each that follows the organization's settings
 * as null.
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
final readonly class ProgramInput
{
    /** The field under which the change form carries the text its page was drawn with. */
    public const string DRAWN = 'drawn';

    /** The field that holds the organization's currency, as the page drew it. */
    public const string CURRENCY = 'currency';

    /** The field the length is typed in, in minutes. */
    public const string LENGTH = 'lengthMinutes';

    /** The operation's field the length is sent as, in seconds, which a refusal names. */
    public const string LENGTH_SENT = 'lengthSeconds';

    /** The field the categories are ticked in. */
    public const string CATEGORIES = 'categoryIds';

    /** The field the certifications it grants are ticked in, drawn only for an admin who may manage certifications. */
    public const string GRANTED = 'grantedCertificationIds';

    /** The field the certifications it refreshes are ticked in, drawn only for an admin who may manage certifications. */
    public const string REFRESHED = 'refreshedCertificationIds';

    /** The field the certifications it requires before registering are ticked in. */
    public const string REQUIRED = 'requiredCertificationIds';

    /** The field the roster type is chosen in, by its key. */
    public const string ROSTER_TYPE = 'rosterType';

    /** The field the roster scope is chosen in, by its value. */
    public const string ROSTER_SCOPE = 'rosterScope';

    /** The operations' field of the fields instructors can edit, which a refusal names, the drawn text is kept under and each pill sends its field's token in ({@see EditableFieldWords::token()}). */
    public const string EDITABLE = 'instructorEditableFields';

    /** The field that says the list was drawn to be chosen, so that one drawn disabled sends nothing. */
    public const string EDITABLE_SENT = 'editableFieldsSent';

    /**
     * The field that says whether every class of the program asks the people checked in for a review once its
     * attendance is handed in (EVT-47), `1` or `0`: a switch, after a hidden `0`, so one left off sends `0`.
     * It is read only while {@see REVIEWS_FOLLOWS} is off. The page draws it with `''` where the program
     * follows the setting.
     */
    public const string SESSION_REVIEWS = 'reviewsAsked';

    /**
     * The switch Use the organization's settings of the group Reviews, `1` or `0` after a hidden `0`: on, the
     * program follows the setting `reviewsAsked`. The group Registration and cancellation's own switch
     * takes {@see TermsForm::FOLLOWS} on the same form.
     */
    public const string REVIEWS_FOLLOWS = 'reviewsFollowOrganizationSettings';

    /** Seconds in a minute: the length is typed in minutes. */
    public const int MINUTE = 60;

    /** The field of the program's type, Class or Event, asked of a new program alone (EVT-1). */
    public const string TYPE = 'type';

    /** The field of how a person comes to every session of it, `here` or `none` (EVT-28). */
    public const string REGISTRATION = 'registration';

    /** The field of whether an Event program asks agreements, a hidden `1` and the tick Override Agreements, ask for none sending `0`. */
    public const string AGREEMENTS = 'agreementsAsked';

    /** What a person is told of a field that cannot be sent. */
    private const string NOT_SENT = 'Some of what was entered needs another look.';

    /** The fields typed as text, and sent as they were typed. */
    private const array TEXTS = ['name', 'description'];

    /**
     * @param  Request  $request  The form's request.
     */
    public function __construct(private Request $request) {}

    /**
     * The program to make, of the type chosen ({@see TYPE}): what is left empty is left out, so the program
     * does not set it. An Event program is sent none of a class's own fields, its instructors' editable
     * fields, roster, certifications and reviews, which the form draws disabled for it (EVT-1).
     *
     * @return CreateProgramRequest|Refusal Malformed, on the field, for what cannot be sent.
     */
    public function toCreate(): CreateProgramRequest|Refusal
    {
        PricingLevelForm::keptSeatLimit($this->request);
        $faults = [];
        $type = ProgramType::tryFrom(FormInput::text($this->request, self::TYPE));
        if ($type === null) {
            $faults[self::TYPE] = 'Choose Class or Event.';
        }
        $class = $type !== ProgramType::Event;
        $read = $this->read($faults);
        $whoCanCome = WhoCanComeForm::read($this->request, $faults);
        $changeAllowed = null;
        $terms = TermsForm::toSend($this->request, null, $faults, changeAllowed: $changeAllowed);
        $levels = PricingLevelForm::typed($this->request) ? PricingLevelForm::read($this->request, $this->currency(), true, $faults) : Omitted::Field;
        if ($faults !== []) {
            return self::invalidArgument($faults);
        }
        $access = $this->access(false);
        if ($access instanceof Refusal) {
            return $access;
        }
        $rosterType = FormInput::text($this->request, self::ROSTER_TYPE);
        $rosterScope = RosterScope::tryFrom(FormInput::text($this->request, self::ROSTER_SCOPE));
        $editable = $this->editableFields();
        if ($editable instanceof Refusal) {
            return $editable;
        }
        $reviewsFollow = FormInput::text($this->request, self::REVIEWS_FOLLOWS);
        $reviews = FormInput::text($this->request, self::SESSION_REVIEWS);

        return new CreateProgramRequest(
            $read['name'],
            $type ?? ProgramType::ClassValue,
            $read['description'] === '' ? Omitted::Field : $read['description'],
            $levels,
            $read['lengthSeconds'] ?? Omitted::Field,
            $read['seats'] ?? Omitted::Field,
            FormInput::values($this->request, self::CATEGORIES) === [] ? Omitted::Field : FormInput::values($this->request, self::CATEGORIES),
            pricingLevelChangeHoursBefore: $terms[TermsForm::CHANGE] ?? Omitted::Field,
            pricingLevelChangeAllowed: $changeAllowed ?? Omitted::Field,
            keepsMaterialsFee: TermsForm::keepsFeeToSend($this->request, null),
            cancelHoursBefore: array_key_exists(TermsForm::CANCEL, $terms) ? $terms[TermsForm::CANCEL] : Omitted::Field,
            cancellationFeePercent: array_key_exists(TermsForm::FEE, $terms) ? $terms[TermsForm::FEE] : Omitted::Field,
            registrationClosesHoursBefore: array_key_exists(TermsForm::CLOSES, $terms) ? $terms[TermsForm::CLOSES] : Omitted::Field,
            grantedCertificationIds: ! $class || FormInput::values($this->request, self::GRANTED) === [] ? Omitted::Field : FormInput::values($this->request, self::GRANTED),
            refreshedCertificationIds: ! $class || FormInput::values($this->request, self::REFRESHED) === [] ? Omitted::Field : FormInput::values($this->request, self::REFRESHED),
            requiredCertificationIds: ! $class || FormInput::values($this->request, self::REQUIRED) === [] ? Omitted::Field : FormInput::values($this->request, self::REQUIRED),
            whoCanCome: $whoCanCome ?? Omitted::Field,
            rosterType: ! $class || $rosterType === '' || $rosterType === RosterTypeWords::STANDARD ? Omitted::Field : $rosterType,
            rosterScope: ! $class || $rosterScope === null || $rosterScope === RosterScope::Registered ? Omitted::Field : $rosterScope,
            instructorEditableFields: ! $class || $editable === null || $editable === [] ? Omitted::Field : array_map(static fn (array $item): CreateProgramRequestInstructorEditableFields => new CreateProgramRequestInstructorEditableFields($item[0], $item[1] ?? Omitted::Field), $editable),
            access: $access,
            documentIds: CarriedDocuments::toSend($this->request) ?? Omitted::Field,
            itemIds: ListedItemsChoice::toSend($this->request) ?? Omitted::Field,
            reviewsAsked: ! $class || $reviewsFollow !== '0' || $reviews === '' ? Omitted::Field : $reviews === '1',
            agreementsAsked: $class || FormInput::text($this->request, self::AGREEMENTS) === '' ? Omitted::Field : FormInput::text($this->request, self::AGREEMENTS) === '1',
            registration: SessionRegistration::tryFrom(FormInput::text($this->request, self::REGISTRATION)) ?? Omitted::Field,
        );
    }

    /**
     * The program's fields to change: each one typed otherwise than the page was drawn with, an emptied
     * default sent as null.
     *
     * @return ChangeProgramRequest|Refusal|null Malformed, on the field, for what cannot be sent; null when
     *                                           no field was changed.
     */
    public function toChange(): ChangeProgramRequest|Refusal|null
    {
        PricingLevelForm::keptSeatLimit($this->request);
        $changed = static fn (string $field): bool => true;
        if (is_array($this->request->request->all()[self::DRAWN] ?? null)) {
            $drawn = FormInput::group($this->request, self::DRAWN);
            $changed = function (string $typed) use ($drawn): bool {
                $was = $drawn[$typed] ?? null;

                return ! is_string($was) || self::oneEnding($was) !== self::oneEnding(FormInput::text($this->request, $typed));
            };
        }
        $faults = [];
        $read = $this->read($faults);
        $whoCanCome = WhoCanComeForm::read($this->request, $faults);
        $changeAllowed = null;
        $terms = TermsForm::toSend($this->request, is_array($this->request->request->all()[self::DRAWN] ?? null) ? FormInput::group($this->request, self::DRAWN) : [], $faults, changeAllowed: $changeAllowed);
        $drawnLevels = FormInput::group($this->request, self::DRAWN)[PricingLevelForm::FIELD] ?? null;
        $levels = PricingLevelForm::changed($this->request, is_string($drawnLevels) ? $drawnLevels : null) ? PricingLevelForm::read($this->request, $this->currency(), true, $faults) : Omitted::Field;
        if ($faults !== []) {
            return self::invalidArgument($faults);
        }
        $access = $this->access(true);
        if ($access instanceof Refusal) {
            return $access;
        }
        $categories = FormInput::values($this->request, self::CATEGORIES);
        $reviews = $this->reviewsChange($changed);
        $rosterType = FormInput::text($this->request, self::ROSTER_TYPE);
        $rosterScope = RosterScope::tryFrom(FormInput::text($this->request, self::ROSTER_SCOPE));
        $editable = $this->editableFields();
        if ($editable instanceof Refusal) {
            return $editable;
        }
        $editableDrawn = FormInput::group($this->request, self::DRAWN)[self::EDITABLE] ?? null;
        $editableChanged = $editable !== null && (! is_string($editableDrawn) || $editableDrawn !== self::signature($editable));
        $change = new ChangeProgramRequest(
            $changed('name') ? $read['name'] : Omitted::Field,
            $changed('description') ? $read['description'] : Omitted::Field,
            $levels,
            $changed(self::LENGTH) ? $read['lengthSeconds'] : Omitted::Field,
            $changed('seats') ? $read['seats'] : Omitted::Field,
            $this->categoriesChanged($categories) ? $categories : Omitted::Field,
            pricingLevelChangeHoursBefore: array_key_exists(TermsForm::CHANGE, $terms) ? $terms[TermsForm::CHANGE] : Omitted::Field,
            pricingLevelChangeAllowed: $changeAllowed ?? Omitted::Field,
            keepsMaterialsFee: TermsForm::keepsFeeToSend($this->request, is_array($this->request->request->all()[self::DRAWN] ?? null) ? FormInput::group($this->request, self::DRAWN) : []),
            cancelHoursBefore: array_key_exists(TermsForm::CANCEL, $terms) ? $terms[TermsForm::CANCEL] : Omitted::Field,
            cancellationFeePercent: array_key_exists(TermsForm::FEE, $terms) ? $terms[TermsForm::FEE] : Omitted::Field,
            registrationClosesHoursBefore: array_key_exists(TermsForm::CLOSES, $terms) ? $terms[TermsForm::CLOSES] : Omitted::Field,
            grantedCertificationIds: $this->ticksChanged(self::GRANTED) ? FormInput::values($this->request, self::GRANTED) : Omitted::Field,
            refreshedCertificationIds: $this->ticksChanged(self::REFRESHED) ? FormInput::values($this->request, self::REFRESHED) : Omitted::Field,
            requiredCertificationIds: $this->ticksChanged(self::REQUIRED) ? FormInput::values($this->request, self::REQUIRED) : Omitted::Field,
            whoCanCome: $whoCanCome !== null && WhoCanComeForm::changed($this->request, $whoCanCome) ? $whoCanCome : Omitted::Field,
            rosterType: $rosterType !== '' && $changed(self::ROSTER_TYPE) ? $rosterType : Omitted::Field,
            rosterScope: $rosterScope !== null && $changed(self::ROSTER_SCOPE) ? $rosterScope : Omitted::Field,
            instructorEditableFields: $editable !== null && $editableChanged ? array_map(static fn (array $item): ChangeProgramRequestInstructorEditableFields => new ChangeProgramRequestInstructorEditableFields($item[0], $item[1] ?? Omitted::Field), $editable) : Omitted::Field,
            access: $access,
            documentIds: CarriedDocuments::toSend($this->request) ?? Omitted::Field,
            itemIds: ListedItemsChoice::toSend($this->request) ?? Omitted::Field,
            reviewsAsked: $reviews,
            agreementsAsked: FormInput::text($this->request, self::AGREEMENTS) !== '' && $changed(self::AGREEMENTS) ? FormInput::text($this->request, self::AGREEMENTS) === '1' : Omitted::Field,
            registration: SessionRegistration::tryFrom(FormInput::text($this->request, self::REGISTRATION)) !== null && $changed(self::REGISTRATION) ? SessionRegistration::from(FormInput::text($this->request, self::REGISTRATION)) : Omitted::Field,
        );

        return $change->toArray() === [] ? null : $change;
    }

    /**
     * Whether its classes ask for a review, as the group Reviews sends it on a change: null where the switch
     * Use the organization's settings is on and the page drew the program's own yes or no; the switch's yes
     * or no where it is off and differs from what the page drew; left out otherwise, and where the group was
     * not drawn to be sent.
     *
     * @param  \Closure(string): bool  $changed  Whether a field was typed otherwise than the page drew it.
     */
    private function reviewsChange(\Closure $changed): bool|Omitted|null
    {
        $follows = FormInput::text($this->request, self::REVIEWS_FOLLOWS);
        $reviews = FormInput::text($this->request, self::SESSION_REVIEWS);
        $drawn = FormInput::group($this->request, self::DRAWN)[self::SESSION_REVIEWS] ?? null;
        if ($follows === '1') {
            return is_string($drawn) && $drawn !== '' ? null : Omitted::Field;
        }

        return $follows === '0' && $reviews !== '' && $changed(self::SESSION_REVIEWS) ? $reviews === '1' : Omitted::Field;
    }

    /**
     * What a class's registrations open, as the form's Access fieldset sends it, whole; left out where the
     * form did not draw it, and on a change where it is what the page drew.
     *
     * @param  bool  $change  Whether this is a change, which sends it only where it differs.
     * @return SessionAccessInput|Omitted|Refusal Malformed, on the field, for a window that is not a whole number of minutes.
     */
    private function access(bool $change): SessionAccessInput|Omitted|Refusal
    {
        if (! SessionAccessFields::drawn($this->request)) {
            return Omitted::Field;
        }
        $read = SessionAccessFields::read($this->request, SessionAccessFields::GROUP.'.');
        if ($read instanceof Refusal) {
            return $read;
        }
        $drawn = FormInput::group($this->request, SessionAccessFields::GROUP)[SessionAccessFields::DRAWN] ?? null;

        return $change && is_string($drawn) && $drawn === SessionAccessFields::signature($read) ? Omitted::Field : SessionAccessFields::toInput($read);
    }

    /**
     * The fields instructors can edit, as the form chose them: the pills, in their order, each once.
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
        $tokens = [];
        foreach (FormInput::values($this->request, self::EDITABLE) as $token) {
            $tokens[$token] = true;
        }
        $fields = [];
        foreach (array_keys($tokens) as $token) {
            $field = EditableFieldWords::fromToken((string) $token);
            if ($field === null) {
                return self::invalidArgument([self::EDITABLE => 'Choose a field from the list.']);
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
     * Every plain field of the program form, read as the operations take them: the length in seconds, and
     * null for each default left empty.
     *
     * @param  array<string, string>  $faults  The fields at fault, which a number that cannot be read joins.
     * @return array{name: string, description: string, lengthSeconds: ?int, seats: ?int}
     */
    private function read(array &$faults): array
    {
        $read = [];
        foreach (self::TEXTS as $field) {
            $read[$field] = FormInput::text($this->request, $field);
        }
        $minutes = $this->whole(self::LENGTH, self::LENGTH_SENT, 'Enter a whole number of minutes, or leave it empty.', $faults);
        $read[self::LENGTH_SENT] = $minutes === null ? null : $minutes * self::MINUTE;
        $read['seats'] = $this->whole('seats', 'seats', 'Enter a whole number, or leave it empty.', $faults);

        /** @var array{name: string, description: string, lengthSeconds: ?int, seats: ?int} $read Every field was read above. */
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
    private static function invalidArgument(array $faults): Refusal
    {
        return new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, self::NOT_SENT, 'The frontend could not send a field: an amount or a number it cannot read, a price with no currency, an emptied description or a line with no choice.', $faults, null, null, null, null, null, null, null, null, null, null, null, null));
    }
}
