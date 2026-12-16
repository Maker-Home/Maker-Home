<?php

declare(strict_types=1);

namespace App\Http\Requests\Programs;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Programs\InstructorEditableField;
use App\Enums\Programs\RosterScope;
use App\Enums\Sessions\ProgramType;
use App\Enums\Sessions\SessionRegistration;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Documents\AttachedDocumentFields;
use App\Http\Requests\OneLine;
use App\Http\Requests\People\ProfileFieldRules;
use App\Http\Requests\Sessions\AgreementsAskedFields;
use App\Http\Requests\Sessions\KeepsMaterialsFeeFields;
use App\Http\Requests\Sessions\PricingLevelChangeFields;
use App\Http\Requests\Sessions\PricingLevelFields;
use App\Http\Requests\Sessions\SessionAccessFields;
use App\Http\Requests\Sessions\SessionTermsFields;
use App\Services\Programs\ProgramCertifications;
use App\Services\Programs\ProgramEditableFields;
use App\Support\Api\InputIdNames;
use App\Support\Documents\PlainDocumentText;
use App\Support\Programs\EditableFieldItem;
use App\Support\Refusal;
use App\Support\Sessions\RosterType;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * What the input of making and changing a program shares (docs/design.md EVT-1, EVT-5, AGE-4, R570): its
 * name, its description, its categories, who can come, whether the agreements of its place are asked, its pricing levels, its
 * length and seats, what a session's registrations open, its roster type and its roster scope, with the checks the rules
 * cannot state. A
 * price, the length or the seats sent as null is none, and zero is free. The certifications it grants and
 * those it requires before registering are two lists, each sent whole (CERT-1, CERT-5), and so are the
 * documents a program carries, which only its change takes (CNT-7).
 */
final class ProgramFields
{
    /** What a person reads where an event is sent what a class alone has. */
    public const string NOT_A_CLASS = 'This program is an event, so it has no instructors, pay arrangement, certifications or reviews.';

    /** The most characters a name has. */
    public const int NAME_MAX = 200;

    /** A name: one line. */
    public const string NAME_PATTERN = OneLine::PATTERN;

    /** The most characters a description has. */
    public const int DESCRIPTION_MAX = 20000;

    /** The longest length of a session, in seconds: a day. */
    public const int MOST_LENGTH_SECONDS = 86_400;

    /** The most seats. */
    public const int MOST_SEATS = 1000;

    /** The most categories a program names. */
    public const int MOST_CATEGORIES = 8;

    /** What the list of certifications a program refreshes says. */
    public const string REFRESHED_WORDS = 'The certifications completing a session of it refreshes, whole: each one named becomes refreshed by this program and leaves the program that refreshed it before, and one this program refreshed that is not named is refreshed by no program. Up to 25. Sending it needs the permission certifications.certification.edit too, or it is refused with permissionMissing and nothing is changed. A certification not on record, deleted, or not the caller\'s to manage, is refused with unknownReference. One the caller may not manage that the program refreshes is kept as it is.';

    /** What the list of certifications a program grants says: in the contract and on a refusal of the rules. */
    public const string GRANTED_WORDS = 'The certifications completing a session of it grants, whole: each one named becomes this program\'s and leaves the program that granted it before, and one this program granted that is not named is granted by no program. Up to 25. Sending it needs the permission certifications.certification.edit too, or it is refused with permissionMissing and nothing is changed. A certification not on record, deleted, or not the caller\'s to manage, is refused with unknownReference. One the caller may not manage that the program grants is kept as it is.';

    /** What the list of certifications a program requires says. */
    public const string REQUIRED_WORDS = 'The certifications a person must hold, current or due for renewal, before registering for a session of it, whole, none to eight. A program does not require one it grants itself, which is refused with invalidArgument. A certification not on record, deleted, or not the caller\'s to see, is refused with unknownReference. One the caller may not see that the program requires is kept as it is.';

    /** What each of the terms a program sends says beside the field's own words (EVT-1, EVT-7). */
    public const string TERMS_WORDS = 'A session of the program starts with it as its own when it is made, and keeps its own after: a later change of the program\'s changes no session already made.';

    /** What a public id is. */
    public const string ID_PATTERN = 'regex:'.InputIdNames::ID_PATTERN;

    /** What the roster type sent says: in the contract. */
    public const string ROSTER_TYPE_WORDS = 'The key of the roster type its sessions\' instructors use: which page they use for each session\'s people, one of those listRosterTypes gives. A key that is not declared is refused with unknownReference.';

    /** What the roster scope sent says: in the contract. */
    public const string ROSTER_SCOPE_WORDS = 'Whom its sessions\' instructors see: `registered`, the people registered for the sessions they teach; or `notCompleted`, with them every member in good standing who has not completed it, for an instructor on its list of instructors. `notCompleted` asks the permission members.personList.view for every person too, or it is refused with permissionMissing and nothing is changed; and a program that grants no certification is refused it with programGrantsNothing. A program that later grants nothing reads as `registered`.';

    /** What the list of the fields instructors may edit says: in the contract. */
    public const string EDITABLE_WORDS = 'The fields of a person its sessions\' instructors may set for their students, whole, in the order they are shown, up to 20; empty for none, which a program starts with. Each is a person\'s own field (`privatePhoto`, `dateOfBirth`, `emergencyContact`) or one of the organization\'s fields (`profileField`, with its `profileFieldKey`). A field named twice is refused with invalidArgument, and one of the organization\'s fields not in use with unknownReference. Each field added asks the caller, for every person, the permission that field\'s own set asks (members.privatePhoto.edit; members.dateOfBirth.edit for the date of birth; members.person.edit for the emergency contact and the organization\'s fields), or it is refused with permissionMissing naming it and nothing is changed. Removing one asks nothing more.';

    /** What the list of the documents it carries says: in the contract. */
    /** What the tick that asks for reviews means, on a create and a change alike (EVT-47). */
    public const string REVIEWS_WORDS = 'Whether each session of the program asks the people checked in at it for a review once its attendance is handed in (EVT-47); null for the setting reviewsAsked. A class\'s alone: sent at all for a program of type event, null included, it is refused with notAClass.';

    public const string DOCUMENTS_WORDS = 'The documents it carries, whole, in the order they are shown, up to 20: a handout of its sessions, which a person finds on a session\'s page and on their registration. Empty for none, which a program starts with. One document may also go with a certification. A document named twice is refused with invalidArgument, and one not on record, retired, or one the caller neither reads nor writes that the program does not carry already, with unknownReference.';

    /** What an item's field says. */
    public const string EDITABLE_FIELD_WORDS = 'The field.';

    /** What an item's key says. */
    public const string EDITABLE_KEY_WORDS = 'The key of the organization\'s field: sent exactly where the field is `profileField`, or the item is refused with invalidArgument.';

    /** What the field of how a person comes says (EVT-28). */
    public const string REGISTRATION_WORDS = 'How a person comes to every session of it: here, where they register here, or none, where they just come and it is free: the prices of its levels are zero for its sessions and they have no seat limit. Every session of it answers it. It is set to none only while no published session of it that is not over holds a registration that is not canceled, or it is refused with programHasRegistrations.';

    /**
     * The rules of every field: the name required where a program is made, and every other field optional.
     *
     * @param  bool  $creating  Whether a program is being made, which needs its name.
     * @return array<string, list<mixed>>
     */
    public static function rules(bool $creating): array
    {
        $rules = [
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'min:1', 'max:'.self::NAME_MAX, self::NAME_PATTERN],
            'description' => ['sometimes', 'string', 'max:'.self::DESCRIPTION_MAX, PlainDocumentText::body()],
        ];
        $rules = [...$rules, ...PricingLevelFields::rules()];

        return [
            ...$rules,
            'lengthSeconds' => ['sometimes', 'nullable', 'integer:strict', 'min:1', 'max:'.self::MOST_LENGTH_SECONDS],
            'seats' => ['sometimes', 'nullable', 'integer:strict', 'min:1', 'max:'.self::MOST_SEATS],
            'categoryIds' => ['sometimes', 'list', 'max:'.self::MOST_CATEGORIES],
            'categoryIds.*' => ['string', self::ID_PATTERN, 'distinct'],
            ...PricingLevelChangeFields::rules(),
            ...SessionTermsFields::rules(),
            ...KeepsMaterialsFeeFields::rules(),
            'rosterType' => ['sometimes', 'string', 'regex:'.RosterType::KEY_PATTERN],
            'rosterScope' => ['sometimes', 'string', Rule::enum(RosterScope::class)],
            'grantedCertificationIds' => ['sometimes', 'list', 'max:'.ProgramCertifications::MOST_GRANTED],
            'grantedCertificationIds.*' => ['string', self::ID_PATTERN, 'distinct'],
            'refreshedCertificationIds' => ['sometimes', 'list', 'max:'.ProgramCertifications::MOST_GRANTED],
            'refreshedCertificationIds.*' => ['string', self::ID_PATTERN, 'distinct'],
            'requiredCertificationIds' => ['sometimes', 'list', 'max:'.ProgramCertifications::MOST_REQUIRED],
            'requiredCertificationIds.*' => ['string', self::ID_PATTERN, 'distinct'],
            ProgramEditableFields::FIELD => ['sometimes', 'list', 'max:'.ProgramEditableFields::MOST],
            ProgramEditableFields::FIELD.'.*' => ['array'],
            ProgramEditableFields::FIELD.'.*.field' => ['required', 'string', Rule::enum(InstructorEditableField::class)],
            ProgramEditableFields::FIELD.'.*.profileFieldKey' => ['sometimes', 'string', ProfileFieldRules::KEY_PATTERN],
            ...AttachedDocumentFields::rules(),
            'reviewsAsked' => ['sometimes', 'nullable', 'boolean:strict'],
            ...AgreementsAskedFields::rules(),
            'registration' => ['sometimes', Rule::enum(SessionRegistration::class)],
            ...($creating ? ['type' => ['required', Rule::enum(ProgramType::class)]] : []),
            ...WhoCanComeFields::rules(false),
            ...SessionAccessFields::rules(true),
        ];
    }

    /**
     * The checks the rules cannot state: a name sent is not empty, no band is given two lines, no tool is
     * named twice, each door kept unlocked is one of the areas, named once, and hours are not sent with a
     * change of pricing level not allowed.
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
                    $validator->errors()->add('name', 'A program has a name.');
                }
            },
            WhoCanComeFields::FIELD.'.ageLines' => WhoCanComeFields::after($request),
            PricingLevelChangeFields::FIELD => PricingLevelChangeFields::after($request),
            ProgramEditableFields::FIELD => self::editableAfter($request),
            SessionAccessFields::FIELD.'.tools' => SessionAccessFields::after($request, true),
            SessionAccessFields::FIELD.'.unlockAreas' => SessionAccessFields::unlockAfter($request, true),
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
        $items = $request->input(ProgramEditableFields::FIELD);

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
                    $validator->errors()->add(ProgramEditableFields::FIELD.".{$index}.profileFieldKey", 'A key is sent exactly for one of the organization\'s fields.');

                    continue;
                }
                $identity = (new EditableFieldItem($field, is_string($key) ? $key : null))->identity();
                if (isset($seen[$identity])) {
                    $validator->errors()->add(ProgramEditableFields::FIELD.".{$index}", 'This field is named twice.');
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
        $items = $request->validated(ProgramEditableFields::FIELD);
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
     * @param  string  $field  The field: what the program grants, or what it requires.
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
     * The fields of a class alone sent with a value, for a program of type event, which takes none (EVT-1):
     * its instructors' editable fields, roster type and scope, whether reviews are asked, and the
     * certifications it grants, refreshes and requires. Whether reviews are asked is counted sent whatever
     * its value, null and false included, since an event holds no such fact to set or to clear.
     *
     * @param  ApiRequest  $request  The request, validated.
     * @return list<string> The fields, in the order they are named.
     */
    public static function classFieldsSent(ApiRequest $request): array
    {
        /** @var array<string, mixed> $body */
        $body = $request->validated();
        $sent = [];
        foreach ([ProgramEditableFields::FIELD, 'rosterType', 'rosterScope', 'reviewsAsked', 'grantedCertificationIds', 'refreshedCertificationIds', 'requiredCertificationIds'] as $field) {
            $value = $body[$field] ?? null;
            if (($field === 'reviewsAsked' && array_key_exists($field, $body)) || ($value !== null && $value !== [] && $value !== false)) {
                $sent[] = $field;
            }
        }

        return $sent;
    }

    /**
     * The refusal of a program of type event sent what a class alone has, or of a class sent that it asks no
     * agreements; null where neither was sent.
     *
     * @param  ApiRequest  $request  The request, validated.
     * @param  ProgramType  $type  The program's type.
     */
    public static function typeRefusal(ApiRequest $request, ProgramType $type): ?Refusal
    {
        if ($type === ProgramType::EventProgram) {
            $sent = self::classFieldsSent($request);

            return $sent === [] ? null : new Refusal(RefusalCode::NotAClass, self::NOT_A_CLASS, 'A program of type event takes none of the facts of a class: '.implode(', ', $sent).'.', array_fill_keys($sent, self::NOT_A_CLASS));
        }

        return $request->validated(AgreementsAskedFields::FIELD) === false
            ? new Refusal(RefusalCode::InvalidArgument, AgreementsAskedFields::CLASS_WORDS, 'A program of type class always asks the agreements.', [AgreementsAskedFields::FIELD => AgreementsAskedFields::CLASS_WORDS])
            : null;
    }

    /**
     * How a person comes, as sent; null where it was not sent.
     *
     * @param  array<string, mixed>  $body  The validated input.
     */
    public static function registration(array $body): ?SessionRegistration
    {
        $sent = $body['registration'] ?? null;

        return is_string($sent) ? SessionRegistration::from($sent) : null;
    }
}
