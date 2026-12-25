<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Http\Requests\ApiRequest;
use App\Services\Registrations\RegistrationSearch;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use Illuminate\Validation\Validator;

/**
 * The input of finding a person registered for a session by a typed name (EVT-9, HW-11): what
 * was typed, in the query, three characters at least, counted as it is matched: folded and trimmed, so
 * spaces and hyphens are not letters of a name.
 */
#[Describes('What was typed of the person\'s name, 3 to 100 characters: a registration is found where a word of its person\'s display name starts with it, ignoring case and accents. Spaces and hyphens are not counted toward the three.', field: 'name', checkedBeyondRules: true)]
#[Filter('name', reads: 'registration')]
final class ListSessionRegistrationMatchesRequest extends ApiRequest
{
    /** The fewest characters a search takes. */
    public const int NAME_MIN_LENGTH = 3;

    /** The most characters a search takes. */
    public const int NAME_MAX_LENGTH = 100;

    /** The words of a name too short to search by. */
    private const string TOO_SHORT = 'Type at least three letters of the name.';

    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:'.self::NAME_MIN_LENGTH, 'max:'.self::NAME_MAX_LENGTH],
        ];
    }

    /**
     * The words of a name too short to search by.
     *
     * @return array<string, string>
     */
    #[\Override]
    public function messages(): array
    {
        return ['name.min' => self::TOO_SHORT];
    }

    /**
     * The check the rules cannot state: what is left of the name once folded and trimmed is three
     * characters at least.
     *
     * @return array<string, \Closure(Validator): void> The check, by the field it can fail.
     */
    public function after(): array
    {
        return ['name' => function (Validator $validator): void {
            $typed = $this->input('name');
            if (! $validator->errors()->has('name') && is_string($typed) && mb_strlen(RegistrationSearch::words($typed)) < self::NAME_MIN_LENGTH) {
                $validator->errors()->add('name', self::TOO_SHORT);
            }
        }];
    }

    /**
     * What was typed.
     */
    public function name(): string
    {
        return (string) $this->validated('name');
    }
}
