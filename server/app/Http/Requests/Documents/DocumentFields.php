<?php

declare(strict_types=1);

namespace App\Http\Requests\Documents;

use App\Enums\PeopleSets\PeopleSetKey;
use App\Http\Requests\ApiRequest;
use App\Support\Documents\DocumentText;
use App\Support\Documents\PlainDocumentText;
use App\Support\PeopleSets\PeopleSetChoice;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The rules the documents part's form requests share (docs/design.md CNT-1): a title, a body, and an
 * audience, which is an object naming a set of people and, for a set that names one, the plan or role,
 * or null for everyone. A body may be empty, for a document that is a title and its files, so it is one of
 * the fields whose whole value is the caller's own ({@see OWN_VALUES}).
 */
final class DocumentFields
{
    /** The fields that take a blank string as any other value: the body. */
    public const array OWN_VALUES = ['body'];

    /** What a plan's or a role's id is. */
    private const string RECORD_ID_PATTERN = 'regex:/^[A-Za-z0-9]{22,64}$/';

    /**
     * The rules of the three fields.
     *
     * @param  bool  $required  Whether each must be sent, as for a new document; otherwise each may be left out.
     * @return array<string, list<mixed>>
     */
    public static function rules(bool $required): array
    {
        return [
            'title' => [$required ? 'required' : 'sometimes', 'string', 'min:1', 'max:'.DocumentText::TITLE_MAX, PlainDocumentText::title()],
            'body' => [$required ? 'present' : 'sometimes', 'string', 'max:'.DocumentText::BODY_MAX, PlainDocumentText::body()],
            'audience' => [$required ? 'present' : 'sometimes', 'nullable', 'array', 'min:1'],
            'audience.set' => ['required_with:audience', Rule::enum(PeopleSetKey::class)],
            'audience.recordId' => ['sometimes', 'string', self::RECORD_ID_PATTERN],
        ];
    }

    /**
     * The checks the rules cannot state: a title sent is not empty, and an audience names a plan or a
     * role exactly where its set is one that names a record.
     *
     * @param  ApiRequest  $request  The request, its input as sent.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public static function after(ApiRequest $request): array
    {
        $title = $request->input('title');
        $audience = $request->input('audience');

        return [
            'title' => static function (Validator $validator) use ($title): void {
                if ($title === '') {
                    $validator->errors()->add('title', 'A document has a title.');
                }
            },
            'audience' => static function (Validator $validator) use ($audience): void {
                if (! is_array($audience) || ! is_string($audience['set'] ?? null)) {
                    return;
                }
                $set = PeopleSetKey::tryFrom($audience['set']);
                if ($set !== null && $set->namesRecord() !== array_key_exists('recordId', $audience)) {
                    $validator->errors()->add('audience', $set->namesRecord() ? 'This set names a plan or a role: send its id as recordId.' : 'This set names no plan or role: send no recordId.');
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
