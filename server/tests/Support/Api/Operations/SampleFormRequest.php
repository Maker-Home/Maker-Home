<?php

declare(strict_types=1);

namespace Tests\Support\Api\Operations;

use App\Support\Api\FormBodyRequest;
use App\Support\Contract\InQuery;

/**
 * The input of a sample one-click answer: the form a mail application sends, and the link's secret in
 * the query.
 */
#[InQuery('secret')]
final class SampleFormRequest extends FormBodyRequest
{
    /**
     * The secret, and the one field of the form.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['secret' => ['required', 'string', 'max:64'], 'List-Unsubscribe' => ['required', 'string', 'in:One-Click']];
    }

    /**
     * The secret.
     */
    public function secret(): string
    {
        return (string) $this->validated('secret');
    }

    /**
     * The form's one field.
     */
    public function answer(): string
    {
        return (string) $this->validated('List-Unsubscribe');
    }
}
