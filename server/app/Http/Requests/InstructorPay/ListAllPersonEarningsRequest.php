<?php

declare(strict_types=1);

namespace App\Http\Requests\InstructorPay;

use App\Enums\InstructorPay\PersonEarningState;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Http\Requests\Sessions\SessionFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use Illuminate\Validation\Rule;

/**
 * The input of listing what instructors earned (INS-4, INS-5): one instructor's, one
 * session's or one status's, where asked, and the page.
 */
#[Describes('Only the lines of this person. An id that names nobody lists nothing.', field: 'personId')]
#[Describes('Only the lines of this session. An id that names no session lists nothing.', field: 'sessionId')]
#[Describes('Only the lines waiting for approval, only those approved and not paid yet, or only those paid.', field: 'state')]
#[Filter('personId', reads: 'person')]
#[Filter('sessionId', reads: 'session')]
#[Filter('state')]
final class ListAllPersonEarningsRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The fields.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'personId' => ['sometimes', 'string', SessionFields::ID_PATTERN],
            'sessionId' => ['sometimes', 'string', SessionFields::ID_PATTERN],
            'state' => ['sometimes', Rule::enum(PersonEarningState::class)],
            ...$this->pageRules(),
        ];
    }

    /**
     * The instructor asked for; null where none was sent.
     */
    public function personId(): ?string
    {
        $value = $this->validated('personId');

        return is_string($value) ? $value : null;
    }

    /**
     * The class asked for; null where none was sent.
     */
    public function sessionId(): ?string
    {
        $value = $this->validated('sessionId');

        return is_string($value) ? $value : null;
    }

    /**
     * The status asked for; null where none was sent.
     */
    public function state(): ?PersonEarningState
    {
        $value = $this->validated('state');

        return is_string($value) ? PersonEarningState::from($value) : null;
    }
}
