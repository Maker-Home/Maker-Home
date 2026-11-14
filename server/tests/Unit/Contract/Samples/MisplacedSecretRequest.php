<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\SecretInput;

/**
 * A form request whose secrets are out of place: one names a field its rules do not declare, and one is
 * declared twice.
 */
#[SecretInput('password')]
#[SecretInput('pin')]
#[SecretInput('password')]
final class MisplacedSecretRequest extends ApiRequest
{
    /**
     * A password.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'password' => ['sometimes', 'string', 'max:200'],
        ];
    }
}
