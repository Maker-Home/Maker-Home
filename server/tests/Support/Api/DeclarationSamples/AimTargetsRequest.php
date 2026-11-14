<?php

declare(strict_types=1);

namespace Tests\Support\Api\DeclarationSamples;

use App\Enums\Catalogue\TokenScope;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\InputDefault;
use App\Support\Contract\SecretInput;
use Illuminate\Validation\Rule;

/**
 * The input of the declaration sample aimed at by a limit, for the route walk's rules of a field a limit
 * is counted by: fields of one spelling (a public id, a list of values, a strict whole number, an enum),
 * an address, and one of each field that may not be counted by.
 */
#[InputDefault('kind', 'plain')]
#[SecretInput('secret')]
final class AimTargetsRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'regex:/^[A-Za-z0-9]{22}$/'],
            'kind' => ['sometimes', 'string', 'in:plain,special'],
            'count' => ['required', 'integer:strict', 'min:1'],
            'listedKind' => ['required', 'string', Rule::enum(TokenScope::class)],
            'address' => ['required', 'string', 'email'],
            'price' => ['required', 'array'],
            'price.amount' => ['required', 'integer:strict'],
            'tags' => ['required', 'list'],
            'tags.*' => ['string', 'in:one,two'],
            'name' => ['required', 'string', 'max:100'],
            'loose' => ['required', 'integer', 'min:1'],
            'note' => ['sometimes', 'string', 'in:yes,no'],
            'maybe' => ['required', 'nullable', 'string', 'in:yes,no'],
            'secret' => ['required', 'string', 'regex:/^[A-Za-z0-9]{40}$/'],
        ];
    }
}
