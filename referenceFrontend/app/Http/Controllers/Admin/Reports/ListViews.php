<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reports;

use App\Support\LocalPath;
use Illuminate\Http\Request;

/**
 * Export on an admin list whose report takes the list's filters (docs/design.md ADM-1, REP-7): the list's
 * own address, which Export's form carries ({@see LIST}), so that a refusal of the export leads back to it.
 */
final readonly class ListViews
{
    /** The field that carries the address of the list a form came from. */
    public const string LIST = 'list';

    /** The shape of a list's address: an admin page, its path alone. */
    private const string ADDRESS = '#^/admin(/[A-Za-z0-9]+)+$#';

    /**
     * The address of the list a form came from, where the request carries one, in its query or its form:
     * an admin page's path alone, so it never leads off the frontend.
     *
     * @param  Request  $request  The request.
     * @return ?string Null where it carries none, or none of that shape.
     */
    public static function listOf(Request $request): ?string
    {
        $list = $request->input(self::LIST);

        return is_string($list) && LocalPath::is($list) && preg_match(self::ADDRESS, $list) === 1 ? $list : null;
    }
}
