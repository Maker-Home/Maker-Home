<?php

declare(strict_types=1);

namespace App\Http\Requests\Certifications;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use Illuminate\Validation\Validator;

/**
 * The input of reading what some certifications require of a person (docs/design.md CERT-15): the
 * certifications, by their ids with a comma between, one to ten, each once.
 */
#[Describes('The certifications whose requirements are read, by their ids with a comma between, one to ten, each once, as `Kq7mZx2NvR9tLb4WpY8sHd,Lr8nAy3OwS0uMc5XqZ9tJe`. Their requirements are answered in the order the certifications are sent. An id named twice is refused with malformed, and one the caller may not grant to this person, or that names no certification in use, with unknownReference.', field: 'certificationId', checkedBeyondRules: true)]
#[Filter('certificationId', reads: 'from')]
final class ListPersonRequirementsRequest extends ApiRequest
{
    /** The most certifications read at once. */
    public const int MOST = 10;

    /** The field that names them. */
    public const string FIELD = 'certificationId';

    /** What one id looks like. */
    private const string ID = '[A-Za-z0-9]{22}';

    /**
     * The certifications.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            self::FIELD => ['required', 'string', 'regex:/^'.self::ID.'(?:,'.self::ID.'){0,'.(self::MOST - 1).'}$/'],
        ];
    }

    /**
     * The check the rules cannot state: each certification is named once.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        $sent = $this->input(self::FIELD);

        return [self::FIELD => static function (Validator $validator) use ($sent): void {
            $ids = is_string($sent) ? explode(',', $sent) : [];
            if (count($ids) !== count(array_unique($ids))) {
                $validator->errors()->add(self::FIELD, 'Each certification is named once.');
            }
        }];
    }

    /**
     * The certifications' ids, in the order sent.
     *
     * @return list<string>
     */
    public function certificationIds(): array
    {
        return explode(',', (string) $this->validated(self::FIELD));
    }
}
