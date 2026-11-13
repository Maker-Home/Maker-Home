<?php

declare(strict_types=1);

namespace App\Support\Admin;

use Illuminate\Http\Request;

/**
 * A field of a page's query as an admin screen reads it: text that was given, or nothing. An empty field
 * is a filter left blank, and a field sent twice is not text, so neither is passed on to the API.
 */
final class QueryText
{
    /**
     * The field's text.
     *
     * @param  Request  $request  The request.
     * @param  string  $name  The field.
     * @return ?string Null when the field is missing, empty or not text.
     */
    public static function of(Request $request, string $name): ?string
    {
        $value = $request->query($name);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * The fields of the query that carry text, by name, for a link that keeps the filters.
     *
     * @param  Request  $request  The request.
     * @param  list<string>  $names  The fields.
     * @return array<string, string>
     */
    public static function all(Request $request, array $names): array
    {
        $given = [];
        foreach ($names as $name) {
            $value = self::of($request, $name);
            if ($value !== null) {
                $given[$name] = $value;
            }
        }

        return $given;
    }
}
