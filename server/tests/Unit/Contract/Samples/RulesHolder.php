<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

use App\Http\Requests\ApiRequest;

/**
 * A form request whose rules a test sets, for the generator, which makes its own instance of the class.
 */
final class RulesHolder extends ApiRequest
{
    /** @var array<string, mixed> The rules the next instance gives. */
    public static array $rules = [];

    /**
     * The rules the test set.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function rules(): array
    {
        return self::$rules;
    }
}
