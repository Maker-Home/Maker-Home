<?php

declare(strict_types=1);

namespace App\Http\Requests\Certifications;

use App\Enums\Certifications\RenewalMethod;
use App\Enums\Requirements\CredentialAccepts;
use App\Enums\Requirements\RequirementType;
use App\Http\Requests\ApiRequest;
use App\Services\Requirements\Requirements;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The fields of a certification as making it and changing it take them (docs/design.md CERT-1, CERT-6,
 * CERT-7, CERT-15), and the words that say what each is for, one set for both. The rules of its list of
 * requirements are stated here once, and both writes check them.
 */
final class CertificationFields
{
    /** The shape of a record's id. */
    public const string ID_PATTERN = 'regex:/^[A-Za-z0-9]{22}$/';

    /** The most days any of the figures may be: a hundred years. */
    public const int MOST_DAYS = 36500;

    /** The longest description, in characters. */
    public const int DESCRIPTION_LENGTH = 2000;

    /** The longest note of a grant and reason of a revocation, in characters. */
    public const int NOTE_LENGTH = 500;

    /** What the name is for. */
    public const string NAME_WORDS = 'What the organization calls the certification, as its members know it.';

    /** What the description is for. */
    public const string DESCRIPTION_WORDS = 'What it is, as plain text.';

    /** What the area is for. */
    public const string AREA_WORDS = 'The area it is managed from, by its id, which the caller must reach: that area\'s steward defines, grants and revokes it. Null for none, which makes it the organization\'s as a whole and a system admin\'s alone. It says nothing of what the certification opens.';

    /** What the validity period is for. */
    public const string VALIDITY_WORDS = 'How many days a period lasts, the first and the last included. Null for one that never expires.';

    /** What the days before renewal opens are for. */
    public const string RENEWAL_OPENS_WORDS = 'How many days before a period\'s last day renewal opens, when a holding is due for renewal.';

    /** What the days after expiry are for. */
    public const string RENEWABLE_AFTER_WORDS = 'How many days after a period\'s last day an expired holding can still be renewed, before it lapses and is earned again from the start.';

    /** What the ways of renewal are for. */
    public const string RENEWAL_METHODS_WORDS = 'The ways it may be renewed, each once.';

    /** What the course is for. */
    public const string COURSE_WORDS = 'The course whose completion grants it, by its id. Null for none.';

    /** What the refresher course is for. */
    public const string REFRESHER_WORDS = 'The course that refreshes it, by its id. Null for none.';

    /** What granting by hand is for. */
    public const string BY_HAND_WORDS = 'Whether a person allowed to grant it may grant it by hand, after a one-to-one check.';

    /** What requiring an identity check is for. */
    public const string ID_CHECK_WORDS = 'Whether it is granted only to a person whose ID check is on record, however it is granted: by hand, or by completing a class. Certifications brought in by an import are granted without it, and nobody who holds it already loses it.';

    /** The name of the schema of a requirement sent, in the contract. */
    public const string REQUIREMENT_SCHEMA = 'requirementInput';

    /** What the list of requirements is for. */
    public const string REQUIREMENTS_WORDS = 'What a person must have before it is granted to them, whole, in the order shown, up to 25: an agreement signed, an ID check on record, or a credential. Each agreement is named once, and an ID check and a credential are asked once each; a list that breaks this is refused with malformed. Empty for none.';

    /** What a requirement's type is for. */
    public const string REQUIREMENT_TYPE_WORDS = 'What it asks: an agreement the person is current in, an ID check on record, or a credential of theirs.';

    /** What a requirement's agreement is for. */
    public const string REQUIREMENT_DOCUMENT_WORDS = 'The agreement, by its document\'s id: sent with the type agreement and with no other. Any agreement in use may be named. One not on record, that need not be signed or that is retired is refused with unknownReference.';

    /** What a requirement's credential is for. */
    public const string REQUIREMENT_ACCEPTS_WORDS = 'Which credential meets it: an access card assigned to the person, a badge they enrolled that has been scanned and accepted, or either. Sent with the type credential and with no other.';

    /** What removing people from the course's channel is for. */
    public const string COURSE_CHANNEL_WORDS = 'Whether a person whose holding of it expires or is revoked is removed from the chat channel of the course that grants it, where the course has one. While it is false, that channel follows completion of the course alone and removes nobody.';

    /**
     * The rules of every field, each preceded by `required` or `sometimes` as the operation asks.
     *
     * @param  string  $presence  `required` for a field making a certification needs, `sometimes` otherwise.
     * @return array<string, list<mixed>>
     */
    public static function rules(string $presence): array
    {
        return [
            'name' => [$presence, 'string', 'min:1', 'max:100'],
            'description' => ['sometimes', 'string', 'max:'.self::DESCRIPTION_LENGTH],
            'areaId' => ['sometimes', 'nullable', 'string', self::ID_PATTERN],
            'validityDays' => ['sometimes', 'nullable', 'integer:strict', 'min:1', 'max:'.self::MOST_DAYS],
            'renewalOpensDays' => ['sometimes', 'integer:strict', 'min:0', 'max:'.self::MOST_DAYS],
            'renewableDaysAfterExpiry' => ['sometimes', 'integer:strict', 'min:0', 'max:'.self::MOST_DAYS],
            'renewalMethods' => ['sometimes', 'list', 'max:'.count(RenewalMethod::cases())],
            'renewalMethods.*' => ['distinct', Rule::enum(RenewalMethod::class)],
            'courseId' => ['sometimes', 'nullable', 'string', self::ID_PATTERN],
            'refresherCourseId' => ['sometimes', 'nullable', 'string', self::ID_PATTERN],
            'grantedByHand' => ['sometimes', 'boolean:strict'],
            'requiresIdCheck' => ['sometimes', 'boolean:strict'],
            'removesFromCourseChannel' => ['sometimes', 'boolean:strict'],
            Requirements::FIELD => ['sometimes', 'list', 'max:'.Requirements::MOST],
            Requirements::FIELD.'.*' => ['array:type,documentId,accepts'],
            Requirements::FIELD.'.*.type' => ['required', Rule::enum(RequirementType::class)],
            Requirements::FIELD.'.*.documentId' => ['sometimes', 'string', self::ID_PATTERN],
            Requirements::FIELD.'.*.accepts' => ['sometimes', Rule::enum(CredentialAccepts::class)],
        ];
    }

    /**
     * The checks of the list of requirements the rules cannot state, each keyed by the field it can fail: an
     * agreement names its document and no other type does, a credential says which it accepts and no other type
     * does, each agreement is named once, and an ID check and a credential are asked once each.
     *
     * @param  ApiRequest  $request  The request, its input as sent.
     * @return array<string, \Closure(Validator): void>
     */
    public static function afterRequirements(ApiRequest $request): array
    {
        $sent = $request->input(Requirements::FIELD);
        $items = [];
        foreach (is_array($sent) ? $sent : [] as $index => $item) {
            if (is_array($item) && is_string($item['type'] ?? null) && RequirementType::tryFrom($item['type']) !== null) {
                $items[Requirements::FIELD.".{$index}"] = [RequirementType::from($item['type']), $item];
            }
        }

        return [
            Requirements::FIELD => static function (Validator $validator) use ($items): void {
                $types = [];
                foreach ($items as [$type]) {
                    if ($type !== RequirementType::Agreement) {
                        $types[] = $type->value;
                    }
                }
                if (count($types) !== count(array_unique($types))) {
                    $validator->errors()->add(Requirements::FIELD, 'An ID check and a credential are each asked once.');
                }
            },
            Requirements::FIELD.'.*.documentId' => static function (Validator $validator) use ($items): void {
                $documents = [];
                foreach ($items as $field => [$type, $item]) {
                    if (array_key_exists('documentId', $item) !== ($type === RequirementType::Agreement)) {
                        $validator->errors()->add("{$field}.documentId", $type === RequirementType::Agreement ? 'An agreement names its document.' : 'Only an agreement names a document.');
                    } elseif (is_string($item['documentId'] ?? null)) {
                        if (in_array($item['documentId'], $documents, true)) {
                            $validator->errors()->add("{$field}.documentId", 'Each agreement is named once.');
                        }
                        $documents[] = $item['documentId'];
                    }
                }
            },
            Requirements::FIELD.'.*.accepts' => static function (Validator $validator) use ($items): void {
                foreach ($items as $field => [$type, $item]) {
                    if (array_key_exists('accepts', $item) !== ($type === RequirementType::Credential)) {
                        $validator->errors()->add("{$field}.accepts", $type === RequirementType::Credential ? 'A credential says which it accepts.' : 'Only a credential says which it accepts.');
                    }
                }
            },
        ];
    }

    /**
     * The list of requirements a body sent, in order; null where it sent none.
     *
     * @param  ApiRequest  $request  The request, validated.
     * @return ?list<array{type: RequirementType, documentId: ?string, accepts: ?CredentialAccepts}>
     */
    public static function requirements(ApiRequest $request): ?array
    {
        $sent = $request->validated(Requirements::FIELD);
        if (! is_array($sent)) {
            return null;
        }
        $requirements = [];
        foreach ($sent as $item) {
            $item = (array) $item;
            $requirements[] = [
                'type' => RequirementType::from((string) $item['type']),
                'documentId' => is_string($item['documentId'] ?? null) ? $item['documentId'] : null,
                'accepts' => is_string($item['accepts'] ?? null) ? CredentialAccepts::from($item['accepts']) : null,
            ];
        }

        return $requirements;
    }

    /**
     * The ways of renewal a body sent; none where it sent none.
     *
     * @param  array<string, mixed>  $validated  The validated body, whose `renewalMethods` is a list of the enum's values.
     * @return list<RenewalMethod>
     */
    public static function renewalMethods(array $validated): array
    {
        $sent = $validated['renewalMethods'] ?? [];

        return array_values(array_map(static fn (mixed $value): RenewalMethod => RenewalMethod::from(is_string($value) ? $value : ''), is_array($sent) ? $sent : []));
    }

    /**
     * A text field a body sent; null where it sent none.
     *
     * @param  array<string, mixed>  $validated  The validated body.
     * @param  string  $field  The field.
     */
    public static function text(array $validated, string $field): ?string
    {
        return is_string($validated[$field] ?? null) ? $validated[$field] : null;
    }

    /**
     * A number field a body sent; null where it sent none, or sent null.
     *
     * @param  array<string, mixed>  $validated  The validated body.
     * @param  string  $field  The field.
     */
    public static function number(array $validated, string $field): ?int
    {
        return is_int($validated[$field] ?? null) ? $validated[$field] : null;
    }
}
