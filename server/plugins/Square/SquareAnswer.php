<?php

declare(strict_types=1);

namespace Plugins\Square;

/**
 * One answer of Square's API that the plugin reads: its status, its JSON body and the API version
 * Square says it answered under, where it says one. Square answers a
 * refused request with a status of 400 to 404 and a body whose `errors` name why, each with a
 * `category` and a `code`, and a `field` naming the request's field it is about where there is one; a
 * declined payment carries the failed payment beside them, as the sandbox answers one.
 */
final readonly class SquareAnswer
{
    /**
     * @param  int  $status  The HTTP status.
     * @param  array<array-key, mixed>  $body  The body, decoded.
     * @param  ?string  $version  The API version its `Square-Version` header names; null where it names none.
     */
    public function __construct(
        public int $status,
        public array $body,
        public ?string $version = null,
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
     * Whether Square answered that something was not found, and named, as the error's `field`, one of
     * the request's fields given: a not-found that names none of them, or no field at all, is not.
     *
     * @param  list<string>  $fields  The request's fields, such as source_id.
     */
    public function notFoundOf(array $fields): bool
    {
        $errors = $this->body['errors'] ?? null;
        if (! is_array($errors)) {
            return false;
        }
        foreach ($errors as $error) {
            if (is_array($error) && ($error['code'] ?? null) === 'NOT_FOUND' && in_array($error['field'] ?? null, $fields, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether Square answered that something was not found and named no field: as it answers a payment
     * of a card on file whose customer it no longer has, and a payment of a single-use token it does not
     * know.
     */
    public function notFoundOfNoField(): bool
    {
        $errors = $this->body['errors'] ?? null;
        if (! is_array($errors)) {
            return false;
        }
        foreach ($errors as $error) {
            if (is_array($error) && ($error['code'] ?? null) === 'NOT_FOUND' && ! isset($error['field'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether Square refused the payer's card: an error of the category `PAYMENT_METHOD_ERROR`, as a
     * payment's decline carries, or the code `INVALID_CARD_DATA` about the field `source_id`, which is
     * how Square refuses to save a card it will not keep on file.
     */
    public function refusesTheCard(): bool
    {
        if ($this->hasErrorOf('PAYMENT_METHOD_ERROR')) {
            return true;
        }
        foreach (is_array($this->body['errors'] ?? null) ? $this->body['errors'] : [] as $error) {
            if (is_array($error) && ($error['code'] ?? null) === 'INVALID_CARD_DATA' && ($error['field'] ?? null) === 'source_id') {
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
