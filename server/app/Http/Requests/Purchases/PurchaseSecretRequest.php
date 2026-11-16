<?php

declare(strict_types=1);

namespace App\Http\Requests\Purchases;

use App\Http\Requests\ApiRequest;

/**
 * The input of an operation on a purchase that takes its secret alone (docs/design.md PAY-2): the
 * purchase's secret, which is its credential, in the query of the read and in the body of a write. Each
 * operation's own request extends it and says what the field is for.
 */
abstract class PurchaseSecretRequest extends ApiRequest
{
    /** The most characters a secret has. */
    public const int SECRET_MAX_LENGTH = 200;

    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    final public function rules(): array
    {
        return [
            'secret' => ['required', 'string', 'max:'.self::SECRET_MAX_LENGTH],
        ];
    }

    /**
     * The purchase's secret.
     */
    final public function secret(): string
    {
        return (string) $this->validated('secret');
    }
}
