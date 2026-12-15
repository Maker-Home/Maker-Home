<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;

/**
 * The input of listing a class's check-ins (docs/design.md EVT-9): the page.
 */
final class ListEventCheckInsRequest extends ApiRequest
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
            ...$this->pageRules(),
        ];
    }
}
