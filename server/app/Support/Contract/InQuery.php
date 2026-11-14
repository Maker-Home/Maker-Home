<?php

declare(strict_types=1);

namespace App\Support\Contract;

/**
 * The one field of a POST's input that travels in the query and not in the body (docs/design.md API-1,
 * LOG-3; decision 47 of the plan): `#[InQuery('token')]` on the form request, once. It is for a value
 * that must stay out of the web server's log, which writes the path and never the query, where the body
 * belongs to a caller of a fixed form, such as the secret of a one-click unsubscribe.
 *
 * The field is one the rules declare, a text or a number at the top of the input. The contract writes it
 * as a parameter of the query and leaves it out of the body; the API layer refuses it sent in the body,
 * and refuses any other field of the request sent in the query. Only a POST declares one.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class InQuery
{
    /**
     * @param  string  $field  The field as the rules write its key.
     */
    public function __construct(
        public string $field,
    ) {}

    /**
     * The field a form request declares in its query, if any.
     *
     * @param  class-string  $request  The form request.
     */
    public static function fieldOf(string $request): ?string
    {
        $attributes = (new \ReflectionClass($request))->getAttributes(self::class);

        return $attributes === [] ? null : $attributes[0]->newInstance()->field;
    }
}
