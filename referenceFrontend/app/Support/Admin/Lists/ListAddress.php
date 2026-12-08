<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

use App\Support\Admin\FormInput;
use Illuminate\Http\Request;

/**
 * The address of an admin list as a record's page or a form was given it, checked (docs/design.md ADM-1):
 * the list it names, its query as the list's reader kept it, the address itself, which is the way back, and
 * for a list on a record's page the values of its route's parameters, which every address built from it
 * carries in its path.
 */
final readonly class ListAddress
{
    /** The field of a record's page that carries the address of the list it was opened from. */
    public const string FIELD = 'from';

    /** The longest address that is read as a list's. */
    public const int LENGTH = 1000;

    /**
     * @param  ListDeclaration  $list  The list the address names.
     * @param  ListQuery  $query  Its query, as the list's reader kept it.
     * @param  string  $address  The address as given: a path of this site, with its query.
     * @param  array<string, string>  $routeParameters  The values of the parameters of the list's route, as its path holds them; none for most lists.
     */
    public function __construct(
        public ListDeclaration $list,
        public ListQuery $query,
        public string $address,
        public array $routeParameters = [],
    ) {}

    /**
     * The parts of an address that may be read as a page of this site: a path with no scheme, no host
     * and no fragment, of at most {@see self::LENGTH} characters, with no backslash, space or control
     * character in it, and no segment that is a dot or two, written plainly or encoded, so the path is the
     * one a browser goes to and never climbs out of the part of the site it names.
     *
     * @param  ?string  $address  The text a page or a form was given, which nothing trusts.
     * @return ?array{path?: string, query?: string} Its path and its query, or null for anything else.
     */
    public static function parts(?string $address): ?array
    {
        if ($address === null || $address === '' || strlen($address) > self::LENGTH || ! str_starts_with($address, '/')
            || str_starts_with($address, '//') || str_contains($address, '\\') || preg_match('/[\x00-\x20\x7f]/', $address) === 1) {
            return null;
        }
        $parts = parse_url($address);
        if (! is_array($parts) || isset($parts['scheme']) || isset($parts['host']) || isset($parts['fragment'])) {
            return null;
        }
        if (preg_match('#(^|/)\.{1,2}(/|$)#', rawurldecode($parts['path'] ?? '')) === 1) {
            return null;
        }

        return array_intersect_key($parts, ['path' => true, 'query' => true]);
    }

    /**
     * The list a page was opened from, as its address carries it, the list's address and the place in it, each
     * only where it is short enough to be one, so a press made on the page goes back to the page with the same
     * way back and stepping.
     *
     * @param  Request  $request  The page's request.
     * @return array<string, string>
     */
    public static function keptFrom(Request $request): array
    {
        $kept = [];
        foreach ([self::FIELD, Stepping::AT] as $field) {
            $given = FormInput::query($request, $field);
            if ($given !== null && strlen($given) <= self::LENGTH) {
                $kept[$field] = $given;
            }
        }

        return $kept;
    }
}
