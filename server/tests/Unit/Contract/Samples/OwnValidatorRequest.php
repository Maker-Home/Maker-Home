<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

use App\Http\Requests\ApiRequest;
use Illuminate\Contracts\Validation\Factory;
use Illuminate\Contracts\Validation\Validator;

/**
 * A form request that makes its own validation in place of its rules, which the generator stops at.
 */
final class OwnValidatorRequest extends ApiRequest
{
    /**
     * The fields the contract would be written from.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function rules(): array
    {
        return ['title' => ['required', 'string', 'max:100']];
    }

    /**
     * A validation that checks nothing the rules say.
     *
     * @param  Factory  $factory  Laravel's validation factory.
     */
    public function validator(Factory $factory): Validator
    {
        return $factory->make($this->all(), []);
    }
}
