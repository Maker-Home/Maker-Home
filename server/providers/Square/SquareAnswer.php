<?php

declare(strict_types=1);

namespace Providers\Square;

/**
 * One answer of Square's API that the provider reads: its status and its JSON body. Square answers a
 * refused request with a status of 400 to 404 and a body whose `errors` name why, each with a
 * `category` and a `code`; a declined payment may carry the failed payment beside them.
 */
final readonly class SquareAnswer
{
    /**
     * @param  int  $status  The HTTP status.
     * @param  array<array-key, mixed>  $body  The body, decoded.
     */
    public function __construct(
        public int $status,
        public array $body,
    ) {}

    /**
     * Whether Square did what was asked.
     */
    public function succeeded(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /**
     * An object of the body, by its field.
     *
     * @param  string  $field  The field, such as payment.
     * @return ?array<array-key, mixed>
     */
    public function object(string $field): ?array
    {
        $value = $this->body[$field] ?? null;

        return is_array($value) ? $value : null;
    }

    /**
     * The codes of the errors the body names, in order.
     *
     * @return list<string>
     */
    public function errorCodes(): array
    {
        return SquareTerms::errorCodes($this->body['errors'] ?? null);
    }

    /**
     * Whether any error the body names is of a category.
     *
     * @param  string  $category  The category, such as PAYMENT_METHOD_ERROR.
     */
    public function hasErrorOf(string $category): bool
    {
        $errors = $this->body['errors'] ?? null;
        if (! is_array($errors)) {
            return false;
        }
        foreach ($errors as $error) {
            if (is_array($error) && ($error['category'] ?? null) === $category) {
                return true;
            }
        }

        return false;
    }

    /**
     * The answer's errors in words for an admin: its status and its codes, nothing of its details.
     */
    public function describe(): string
    {
        $codes = $this->errorCodes();

        return "status {$this->status}".($codes === [] ? '' : ' ('.implode(', ', $codes).')');
    }
}
