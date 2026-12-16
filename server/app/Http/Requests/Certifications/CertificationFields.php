<?php

declare(strict_types=1);

namespace App\Http\Requests\Certifications;

use App\Enums\Certifications\RenewalMethod;
use App\Http\Requests\Requirements\RequirementFields;
use App\Support\Api\InputIdNames;
use Illuminate\Validation\Rule;

/**
 * The fields of a certification as making it and changing it take them (docs/design.md CERT-1, CERT-6,
 * CERT-7, CERT-15), and the words that say what each is for, one set for both. The rules of its list of
 * requirements are stated here once, and both writes check them.
 */
final class CertificationFields
{
    /** The shape of a record's id. */
    public const string ID_PATTERN = 'regex:'.InputIdNames::ID_PATTERN;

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
    public const string AREA_WORDS = 'The area it belongs to, by its id, which the caller must reach: that area\'s steward defines, grants and revokes it. Null for none, which makes it the organization\'s as a whole and a system admin\'s alone. It says nothing of what the certification opens.';

    /** What the validity period is for. */
    public const string VALIDITY_WORDS = 'How many days a period lasts, the first and the last included. Null for one that never expires.';

    /** What the days before renewal opens are for. */
    public const string RENEWAL_OPENS_WORDS = 'How many days before a period\'s last day renewal opens, when a holding is due for renewal.';

    /** What the days after expiry are for. */
    public const string RENEWABLE_AFTER_WORDS = 'How many days after a period\'s last day an expired holding can still be renewed, before it lapses and is earned again from the start.';

    /** What the ways of renewal are for. */
    public const string RENEWAL_METHODS_WORDS = 'The ways it may be renewed, each once.';

    /** What the program is for. */
    public const string PROGRAM_WORDS = 'The program whose completion grants it, by its id. Null for none.';

    /** What the refresher program is for. */
    public const string REFRESHER_WORDS = 'The program that refreshes it, by its id. Null for none.';

    /** What the list of requirements is for. */
    public const string REQUIREMENTS_WORDS = 'What a person must have before it is granted to them, whole, in the order shown, up to 25: an agreement signed, an ID check on record, or a credential. Each agreement is named once, and an ID check and a credential are asked once each; a list that breaks this is refused with invalidArgument. Empty for none.';

    /** What the list of the documents it carries says: in the contract (CNT-7). */
    public const string DOCUMENTS_WORDS = 'The documents it carries, whole, in the order they are shown, up to 20: a document a person needs for as long as they may use the tool, such as its procedure, which they find on its card among their certifications. Empty for none. One document may also go with a program. A document named twice is refused with invalidArgument, and one not on record, retired, or one the caller neither reads nor writes that it does not carry already, with unknownReference. A caller who does not manage documents names only those it carries already and those they write as its steward: any other they read is refused with permissionMissing naming messages.document.edit.';

    /** What removing people from the program's channel is for. */
    public const string PROGRAM_CHANNEL_WORDS = 'Whether a person whose holding of it expires or is revoked is removed from the chat channel of the program that grants it, where the program has one. While it is false, that channel follows completion of the program alone and removes nobody.';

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
            'programId' => ['sometimes', 'nullable', 'string', self::ID_PATTERN],
            'refresherProgramId' => ['sometimes', 'nullable', 'string', self::ID_PATTERN],
            'removesFromProgramChannel' => ['sometimes', 'boolean:strict'],
            ...RequirementFields::rules(),
        ];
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
