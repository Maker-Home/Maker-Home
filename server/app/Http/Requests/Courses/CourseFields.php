<?php

declare(strict_types=1);

namespace App\Http\Requests\Courses;

use App\Enums\Courses\InstructorEditableField;
use App\Enums\Courses\RosterScope;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Documents\AttachedDocumentFields;
use App\Http\Requests\Events\AgreementsAskedFields;
use App\Http\Requests\Events\EventAccessFields;
use App\Http\Requests\Events\EventTermsFields;
use App\Http\Requests\Events\KeepsMaterialsFeeFields;
use App\Http\Requests\Events\PricingLevelChangeFields;
use App\Http\Requests\Events\PricingLevelFields;
use App\Http\Requests\OneLine;
use App\Http\Requests\People\ProfileFieldRules;
use App\Services\Courses\CourseCertifications;
use App\Services\Courses\CourseEditableFields;
use App\Support\Courses\EditableFieldItem;
use App\Support\Events\RosterType;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * What the input of making and changing a course shares (docs/design.md EVT-1, EVT-5, AGE-4, R570): its
 * name, its description, its categories, who can come, whether the agreements of its place are asked, its pricing levels, its
 * length and seats, what a class's registrations open, its roster type and its roster scope, with the checks the rules
 * cannot state. A
 * price, the length or the seats sent as null is none, and zero is free. The certifications it grants and
 * those it requires before registering are two lists, each sent whole (CERT-1, CERT-5), and so are the
 * documents a course carries, which only its change takes (CNT-7).
 */
final class CourseFields
{
    /** The most characters a name has. */
    public const int NAME_MAX = 200;

    /** A name: one line. */
    public const string NAME_PATTERN = OneLine::PATTERN;

    /** The most characters a description has. */
    public const int DESCRIPTION_MAX = 20000;

    /** A description: plain text, whose only control characters are tabs and line endings. */
    public const string DESCRIPTION_PATTERN = 'regex:/^[^\x00-\x08\x0B\x0C\x0E-\x1F\x7F]*$/';

    /** The longest length of a meeting, in seconds: a day. */
    public const int MOST_LENGTH_SECONDS = 86_400;

    /** The most seats. */
    public const int MOST_SEATS = 1000;

    /** The most categories a course names. */
    public const int MOST_CATEGORIES = 8;

    /** What the list of certifications a course refreshes says. */
    public const string REFRESHED_WORDS = 'The certifications completing a class of it refreshes, whole: each one named becomes refreshed by this course and leaves the course that refreshed it before, and one this course refreshed that is not named is refreshed by no course. Up to 25. Sending it needs the permission certifications.certification.edit too, or it is refused with permissionMissing and nothing is changed. A certification not on record, deleted, or not the caller\'s to manage, is refused with unknownReference. One the caller may not manage that the course refreshes is kept as it is.';

    /** What the list of certifications a course grants says: in the contract and on a refusal of the rules. */
    public const string GRANTED_WORDS = 'The certifications completing a class of it grants, whole: each one named becomes this course\'s and leaves the course that granted it before, and one this course granted that is not named is granted by no course. Up to 25. Sending it needs the permission certifications.certification.edit too, or it is refused with permissionMissing and nothing is changed. A certification not on record, deleted, or not the caller\'s to manage, is refused with unknownReference. One the caller may not manage that the course grants is kept as it is.';

    /** What the list of certifications a course requires says. */
    public const string REQUIRED_WORDS = 'The certifications a person must hold, current or due for renewal, before registering for a class of it, whole, none to eight. A course does not require one it grants itself, which is refused with invalidArgument. A certification not on record, deleted, or not the caller\'s to see, is refused with unknownReference. One the caller may not see that the course requires is kept as it is.';

    /** What each of the terms a course sends says beside the field's own words (EVT-1, EVT-7). */
    public const string TERMS_WORDS = 'A class of the course starts with it as its own when it is made, and keeps its own after: a later change of the course\'s changes no class already made.';

    /** What a public id is. */
    public const string ID_PATTERN = 'regex:/^[A-Za-z0-9]{22,64}$/';

    /** What the roster type sent says: in the contract. */
    public const string ROSTER_TYPE_WORDS = 'The key of the roster type its classes\' instructors use: which page they use for each class\'s people, one of those listRosterTypes gives. A key that is not declared is refused with unknownReference.';

    /** What the roster scope sent says: in the contract. */
    public const string ROSTER_SCOPE_WORDS = 'Whom its classes\' instructors see: `registered`, the people registered for the classes they teach; or `notCompleted`, with them every member in good standing who has not completed it, for an instructor on its list of instructors. `notCompleted` asks the permission members.personList.view for every person too, or it is refused with permissionMissing and nothing is changed; and a course that grants no certification is refused it with courseGrantsNothing. A course that later grants nothing reads as `registered`.';

    /** What the list of the fields instructors may edit says: in the contract. */
    public const string EDITABLE_WORDS = 'The fields of a person its classes\' instructors may set for their students, whole, in the order they are shown, up to 20; empty for none, which a course starts with. Each is a person\'s own field (`privatePhoto`, `dateOfBirth`, `emergencyContact`) or one of the organization\'s fields (`profileField`, with its `profileFieldKey`). A field named twice is refused with invalidArgument, and one of the organization\'s fields not in use with unknownReference. Each field added asks the caller, for every person, the permission that field\'s own set asks (members.privatePhoto.edit; members.dateOfBirth.edit for the date of birth; members.person.edit for the emergency contact and the organization\'s fields), or it is refused with permissionMissing naming it and nothing is changed. Removing one asks nothing more.';

    /** What the list of the documents it carries says: in the contract. */
    public const string DOCUMENTS_WORDS = 'The documents it carries, whole, in the order they are shown, up to 20: a handout of its classes, which a person finds on a class\'s page and on their registration. Empty for none, which a course starts with. One document may also go with a certification. A document named twice is refused with invalidArgument, and one not on record, retired, or one the caller neither reads nor writes that the course does not carry already, with unknownReference. Left out, it is unchanged.';

    /** What an item's field says. */
    public const string EDITABLE_FIELD_WORDS = 'The field.';

    /** What an item's key says. */
    public const string EDITABLE_KEY_WORDS = 'The key of the organization\'s field: sent exactly where the field is `profileField`, or the item is refused with invalidArgument.';

    /**
     * The rules of every field: the name required where a course is made, and every other field optional.
     *
     * @param  bool  $creating  Whether a course is being made, which needs its name.
     * @return array<string, list<mixed>>
     */
    public static function rules(bool $creating): array
    {
        $rules = [
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'min:1', 'max:'.self::NAME_MAX, self::NAME_PATTERN],
            'description' => ['sometimes', 'string', 'max:'.self::DESCRIPTION_MAX, self::DESCRIPTION_PATTERN],
        ];
        $rules = [...$rules, ...PricingLevelFields::rules()];

        return [
            ...$rules,
            'lengthSeconds' => ['sometimes', 'nullable', 'integer:strict', 'min:1', 'max:'.self::MOST_LENGTH_SECONDS],
            'seats' => ['sometimes', 'nullable', 'integer:strict', 'min:1', 'max:'.self::MOST_SEATS],
            'categoryIds' => ['sometimes', 'list', 'max:'.self::MOST_CATEGORIES],
            'categoryIds.*' => ['string', self::ID_PATTERN, 'distinct'],
            ...AgreementsAskedFields::rules(),
            ...PricingLevelChangeFields::rules(),
            ...EventTermsFields::rules(),
            ...KeepsMaterialsFeeFields::rules(),
            'rosterType' => ['sometimes', 'string', 'regex:'.RosterType::KEY_PATTERN],
            'rosterScope' => ['sometimes', 'string', Rule::enum(RosterScope::class)],
            'grantedCertificationIds' => ['sometimes', 'list', 'max:'.CourseCertifications::MOST_GRANTED],
            'grantedCertificationIds.*' => ['string', self::ID_PATTERN, 'distinct'],
            'refreshedCertificationIds' => ['sometimes', 'list', 'max:'.CourseCertifications::MOST_GRANTED],
            'refreshedCertificationIds.*' => ['string', self::ID_PATTERN, 'distinct'],
            'requiredCertificationIds' => ['sometimes', 'list', 'max:'.CourseCertifications::MOST_REQUIRED],
            'requiredCertificationIds.*' => ['string', self::ID_PATTERN, 'distinct'],
            CourseEditableFields::FIELD => ['sometimes', 'list', 'max:'.CourseEditableFields::MOST],
            CourseEditableFields::FIELD.'.*' => ['array'],
            CourseEditableFields::FIELD.'.*.field' => ['required', 'string', Rule::enum(InstructorEditableField::class)],
            CourseEditableFields::FIELD.'.*.profileFieldKey' => ['sometimes', 'string', ProfileFieldRules::KEY_PATTERN],
            // A course is made with no documents: they are chosen by changing it.
            ...($creating ? [] : AttachedDocumentFields::rules()),
            ...WhoCanComeFields::rules(false),
            ...EventAccessFields::rules(true),
        ];
    }

    /**
     * The checks the rules cannot state: a name sent is not empty, no band is given two lines, no tool is
     * named twice, and each door kept unlocked is one of the areas, named once.
     *
     * @param  ApiRequest  $request  The request, its input as sent.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public static function after(ApiRequest $request): array
    {
        $name = $request->input('name');

        return [
            'name' => static function (Validator $validator) use ($name): void {
                if ($name === '') {
                    $validator->errors()->add('name', 'A course has a name.');
                }
            },
            WhoCanComeFields::FIELD.'.ageLines' => WhoCanComeFields::after($request),
            CourseEditableFields::FIELD => self::editableAfter($request),
            EventAccessFields::FIELD.'.tools' => EventAccessFields::after($request, true),
            EventAccessFields::FIELD.'.unlockAreas' => EventAccessFields::unlockAfter($request, true),
        ];
    }

    /**
     * The check of the list of the fields instructors may edit that the rules cannot state: an item names
     * its organization's field exactly where its field is `profileField`, and no item is named twice.
     *
     * @param  ApiRequest  $request  The request, its input as sent.
     * @return \Closure(Validator): void
     */
    public static function editableAfter(ApiRequest $request): \Closure
    {
        $items = $request->input(CourseEditableFields::FIELD);

        return static function (Validator $validator) use ($items): void {
            if (! is_array($items) || $validator->errors()->isNotEmpty()) {
                return;
            }
            $seen = [];
            foreach (array_values($items) as $index => $item) {
                $field = is_array($item) ? InstructorEditableField::tryFrom((string) ($item['field'] ?? '')) : null;
                if ($field === null) {
                    continue;
                }
                $key = $item['profileFieldKey'] ?? null;
                if (($field === InstructorEditableField::ProfileField) !== is_string($key)) {
                    $validator->errors()->add(CourseEditableFields::FIELD.".{$index}.profileFieldKey", 'A key is sent exactly for one of the organization\'s fields.');

                    continue;
                }
                $identity = (new EditableFieldItem($field, is_string($key) ? $key : null))->identity();
                if (isset($seen[$identity])) {
                    $validator->errors()->add(CourseEditableFields::FIELD.".{$index}", 'This field is named twice.');
                }
                $seen[$identity] = true;
            }
        };
    }

    /**
     * The list of the fields instructors may edit, as validated; null where it was not sent.
     *
     * @param  ApiRequest  $request  The request, validated.
     * @return ?list<EditableFieldItem>
     */
    public static function editableFields(ApiRequest $request): ?array
    {
        $items = $request->validated(CourseEditableFields::FIELD);
        if (! is_array($items)) {
            return null;
        }
        $list = [];
        foreach ($items as $item) {
            if (is_array($item)) {
                $key = $item['profileFieldKey'] ?? null;
                $list[] = new EditableFieldItem(InstructorEditableField::from((string) $item['field']), is_string($key) ? $key : null);
            }
        }

        return $list;
    }

    /**
     * The categories' public ids as validated; null where none were sent.
     *
     * @param  ApiRequest  $request  The request, validated.
     * @return ?list<string>
     */
    public static function categoryIds(ApiRequest $request): ?array
    {
        $ids = $request->validated('categoryIds');

        return is_array($ids) ? array_values(array_map('strval', $ids)) : null;
    }

    /**
     * The roster scope as validated; null where it was not sent.
     *
     * @param  ApiRequest  $request  The request, validated.
     */
    public static function rosterScope(ApiRequest $request): ?RosterScope
    {
        $scope = $request->validated('rosterScope');

        return is_string($scope) ? RosterScope::from($scope) : null;
    }

    /**
     * A list of certifications' public ids as validated; null where it was not sent.
     *
     * @param  ApiRequest  $request  The request, validated.
     * @param  string  $field  The field: what the course grants, or what it requires.
     * @return ?list<string>
     */
    public static function certificationIds(ApiRequest $request, string $field): ?array
    {
        $ids = $request->validated($field);

        return is_array($ids) ? array_values(array_map('strval', $ids)) : null;
    }

    /**
     * A whole number as validated: null for none.
     *
     * @param  ApiRequest  $request  The request, validated.
     * @param  string  $field  The field.
     */
    public static function number(ApiRequest $request, string $field): ?int
    {
        $number = $request->validated($field);

        return is_int($number) ? $number : null;
    }

    /**
     * A description with every line ended by a line feed.
     *
     * @param  string  $description  The description as sent.
     */
    public static function description(string $description): string
    {
        return str_replace(["\r\n", "\r"], "\n", $description);
    }
}
