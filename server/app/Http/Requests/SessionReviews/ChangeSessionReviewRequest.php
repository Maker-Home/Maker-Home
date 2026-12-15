<?php

declare(strict_types=1);

namespace App\Http\Requests\SessionReviews;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Validator;

/**
 * The input of changing a session review (docs/design.md EVT-47): its person withdraws their permission to quote its
 * words.
 */
#[Describes('false withdraws the person\'s permission to quote the review\'s words from now. It takes false alone: permission is given only when the review is sent. Left out, it is unchanged.', field: 'quotable', checkedBeyondRules: true)]
#[Example(['quotable' => false])]
final class ChangeSessionReviewRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['quotable' => ['sometimes', 'boolean:strict']];
    }

    /**
     * The check the rules cannot state: quotable takes false alone.
     *
     * @return array<string, \Closure(Validator): void> The check, by the field it can fail.
     */
    public function after(): array
    {
        return [
            'quotable' => function (Validator $validator): void {
                if ($this->input('quotable') === true) {
                    $validator->errors()->add('quotable', 'Permission to quote is given only when the review is sent, and is only withdrawn here.');
                }
            },
        ];
    }

    /**
     * Whether the permission to quote is withdrawn.
     */
    public function withdrawsQuote(): bool
    {
        return $this->validated('quotable') === false;
    }
}
