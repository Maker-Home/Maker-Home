<?php

declare(strict_types=1);

namespace App\Http\Requests\Documents;

use App\Enums\PeopleSets\PeopleSetKey;
use App\Http\Requests\ApiRequest;
use App\Services\Documents\DocumentInMenuColumn;
use App\Support\Api\InputIdNames;
use App\Support\Documents\DocumentText;
use App\Support\Documents\DocumentWriting;
use App\Support\Documents\PlainDocumentText;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\WebUrl;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The rules the documents part's form requests share (docs/design.md CNT-1, CNT-7, EVT-11): a title and a body, which a
 * version holds; a description, which the document holds apart from its versions, and which a program's and a
 * session's links take by the same rule; an audience, which is an object naming a set of people and, for a set that names one, the
 * plan, role or certification, or null for everyone; and whether the document is listed in the menu. A body may be empty, for a document that is a title and its files, so it is one of
 * the fields whose whole value is the caller's own ({@see OWN_VALUES}). A link's version holds a web address in
 * place of a body, read by {@see WebUrl}.
 */
final class DocumentFields
{
    /** The fields that take a blank string as any other value: the body, and the description, where empty is none. */
    public const array OWN_VALUES = ['body', self::DESCRIPTION];

    /** The field of a description, on a document and on a link. */
    public const string DESCRIPTION = 'description';

    /** The most characters a description has. */
    public const int DESCRIPTION_MAX = 200;

    /** What a description is, as the contract says it of every field that takes one. */
    public const string DESCRIPTION_WORDS = 'What it is, one line of at most 200 characters, shown under its title wherever it is listed: no line feed, tab or control character, and kept without the spaces at its ends. Empty for none.';

    /**
     * The sets a document is never for, refused as a set not known is: CNT-1's audience of a program's
     * registrants is another set, and a document has no audience of one session's registrants, of every
     * instructor or of the people who completed one program.
     */
    private const array SETS_NOT_FOR_DOCUMENTS = [PeopleSetKey::SessionMembers, PeopleSetKey::SessionRegistrants, PeopleSetKey::Instructors, PeopleSetKey::CompletedProgram];

    /** What the id of the record a set names is. */
    private const string RECORD_ID_PATTERN = 'regex:'.InputIdNames::ID_PATTERN;

    /** What a pending migration's refusal of a property says. */
    public const string PENDING = 'You can\'t change who can read it or where it is listed until the update finishes.';

    /**
     * The rules of the text, both required.
     *
     * @return array<string, list<mixed>>
     */
    public static function textRules(): array
    {
        return [
            'title' => ['required', 'string', 'min:1', 'max:'.DocumentText::TITLE_MAX, PlainDocumentText::title()],
            'body' => ['present', 'string', 'max:'.DocumentText::BODY_MAX, PlainDocumentText::body()],
        ];
    }

    /**
     * The rule of a description, of a document or of a link, which may be left out.
     *
     * @return list<mixed>
     */
    public static function descriptionRules(): array
    {
        return ['sometimes', 'string', 'max:'.self::DESCRIPTION_MAX, PlainDocumentText::title()];
    }

    /**
     * A description as it is kept: without the spaces at its ends, empty for none.
     *
     * @param  string|null  $sent  The value validated, text by its rule; null where it was not sent.
     */
    public static function description(mixed $sent): string
    {
        return is_string($sent) ? trim($sent) : '';
    }

    /**
     * The rule of a link's web address, sent in place of a body.
     *
     * @return list<mixed>
     */
    public static function linkAddressRules(): array
    {
        return ['sometimes', 'string', 'min:1', 'max:'.WebUrl::MAX, new WebUrl];
    }

    /**
     * The check the rules cannot state of what a version is given by: exactly one of the fields named is sent,
     * the body first among them.
     *
     * @param  ApiRequest  $request  The request, its input as sent.
     * @param  array<string, string>  $given  Each field a version may be given by, with what a person gives by it:
     *                                        `body` first.
     * @return array<string, \Closure(Validator): void> The check by the body.
     */
    public static function givenOnceCheck(ApiRequest $request, array $given): array
    {
        $sent = array_values(array_filter(array_keys($given), static fn (string $field): bool => $request->exists($field)));

        return [
            'body' => static function (Validator $validator) use ($sent, $given): void {
                if ($sent === []) {
                    $validator->errors()->add('body', 'Give '.self::either(array_values($given), 'or').'.');
                } elseif (count($sent) > 1) {
                    $validator->errors()->add($sent[1], 'Give '.self::either(array_map(static fn (string $field): string => $given[$field], $sent), 'or').', not both.');
                }
            },
        ];
    }

    /**
     * The text a version asked for says, as validated: its title, and its body with every line ended by a line
     * feed; or, for a link, its title and its web address as kept.
     *
     * @param  ApiRequest  $request  The request, validated.
     */
    public static function writing(ApiRequest $request): DocumentWriting
    {
        $title = (string) $request->validated('title');
        $address = $request->validated('linkUrl');

        return is_string($address)
            ? DocumentWriting::link($title, WebUrl::read($address) ?? throw new \LogicException('A web address is read before it is taken.'))
            : new DocumentWriting($title, DocumentText::body((string) $request->validated('body')));
    }

    /**
     * Some things joined as a person reads them: `a, b or c`.
     *
     * @param  list<string>  $things  The things.
     * @param  string  $last  The word before the last.
     */
    private static function either(array $things, string $last): string
    {
        $end = array_pop($things);

        return $things === [] ? (string) $end : implode(', ', $things).' '.$last.' '.$end;
    }

    /**
     * The rules of the properties: the audience and whether it is listed in the menu.
     *
     * @param  bool  $audienceRequired  Whether an audience must be sent, as for a new document; otherwise it
     *                                  may be left out. Whether it is listed may always be left out.
     * @return array<string, list<mixed>>
     */
    public static function propertyRules(bool $audienceRequired): array
    {
        return [
            'audience' => [$audienceRequired ? 'present' : 'sometimes', 'nullable', 'array', 'min:1'],
            'audience.set' => ['required_with:audience', Rule::enum(PeopleSetKey::class)->except(self::SETS_NOT_FOR_DOCUMENTS)],
            'audience.recordId' => ['sometimes', 'string', self::RECORD_ID_PATTERN],
            'inMenu' => ['sometimes', 'boolean:strict'],
        ];
    }

    /**
     * Whether the document is listed, as validated: true where it was not sent.
     *
     * @param  ApiRequest  $request  The request, validated.
     */
    public static function inMenu(ApiRequest $request): bool
    {
        return $request->validated('inMenu') !== false;
    }

    /**
     * The check of the title the rules cannot state: a title sent is not empty.
     *
     * @param  ApiRequest  $request  The request, its input as sent.
     * @return array<string, \Closure(Validator): void> The check by the field it can fail.
     */
    public static function titleCheck(ApiRequest $request): array
    {
        $title = $request->input('title');

        return [
            'title' => static function (Validator $validator) use ($title): void {
                if ($title === '') {
                    $validator->errors()->add('title', 'A document has a title.');
                }
            },
        ];
    }

    /**
     * The checks of the properties the rules cannot state: an audience names a record exactly where
     * its set is one that names a record; and, while the migration that keeps the properties on the document is
     * pending, a property is refused where it would be lost: each sent, for a change, and a document not
     * listed, for a new one.
     *
     * @param  ApiRequest  $request  The request, its input as sent.
     * @param  DocumentInMenuColumn  $column  Whether the migration has run, asked only when a check is made.
     * @param  bool  $change  Whether the request changes a document; otherwise it makes one.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public static function propertyChecks(ApiRequest $request, DocumentInMenuColumn $column, bool $change): array
    {
        $input = $request->all();
        $audience = $input['audience'] ?? null;
        $audienceGuarded = $change && array_key_exists('audience', $input);
        $inMenuGuarded = array_key_exists('inMenu', $input) && ($change || $input['inMenu'] === false);

        return [
            'audience' => static function (Validator $validator) use ($audience, $audienceGuarded, $column): void {
                if ($audienceGuarded && ! $column->isThere()) {
                    $validator->errors()->add('audience', self::PENDING);

                    return;
                }
                if (! is_array($audience) || ! is_string($audience['set'] ?? null)) {
                    return;
                }
                $set = PeopleSetKey::tryFrom($audience['set']);
                if ($set !== null && $set->namesRecord() !== array_key_exists('recordId', $audience)) {
                    $validator->errors()->add('audience', $set->namesRecord() ? 'This set names a record: send its id as recordId.' : 'This set names no record: send no recordId.');
                }
            },
            'inMenu' => static function (Validator $validator) use ($inMenuGuarded, $column): void {
                if ($inMenuGuarded && ! $column->isThere()) {
                    $validator->errors()->add('inMenu', self::PENDING);
                }
            },
        ];
    }

    /**
     * An audience as validated.
     *
     * @param  ApiRequest  $request  The request, validated.
     */
    public static function audience(ApiRequest $request): ?PeopleSetChoice
    {
        $audience = $request->validated('audience');
        if (! is_array($audience)) {
            return null;
        }
        $recordId = $audience['recordId'] ?? null;

        return new PeopleSetChoice(PeopleSetKey::from((string) $audience['set']), is_string($recordId) ? $recordId : null);
    }
}
