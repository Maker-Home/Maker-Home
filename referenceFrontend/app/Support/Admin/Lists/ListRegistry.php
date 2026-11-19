<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * The admin lists the screens registered, one for the application (docs/design.md ADM-1): a screen adds
 * its list's declaration in its own service provider, as it adds its menu entry. A record's page finds
 * here the list whose address it was given, and reads that address only where it is the address of a
 * list registered to step through ({@see steppable()}).
 */
final class ListRegistry
{
    /** @var array<string, ListDeclaration> Each list, by its route's name. */
    private array $lists = [];

    /**
     * Register a list.
     *
     * @param  ListDeclaration  $list  The list's declaration.
     */
    public function add(ListDeclaration $list): void
    {
        $this->lists[$list->routeName] = $list;
    }

    /**
     * A list by its route's name.
     *
     * @param  string  $routeName  The named route of the list's page.
     *
     * @throws \LogicException Where no screen registered it, which is a fault of the code.
     */
    public function named(string $routeName): ListDeclaration
    {
        return $this->lists[$routeName] ?? throw new \LogicException('No list is registered for the route '.$routeName.'.');
    }

    /**
     * The list an address names, read, where the address is one of this site's lists to step through: a
     * list registered with a read of its neighbors ({@see at()}).
     *
     * @param  ?string  $address  The text a record's page was given, which nothing trusts.
     * @param  UrlGenerator  $urls  The site's routes, which give each list's path.
     * @return ?ListAddress Null for anything else.
     */
    public function steppable(?string $address, UrlGenerator $urls): ?ListAddress
    {
        $read = $this->at($address, $urls);

        return $read !== null && $read->list->neighbors !== null ? $read : null;
    }

    /**
     * The list an address names, read, where the address is one of this site's registered lists: a path
     * with no scheme and no host, of at most {@see ListAddress::LENGTH} characters, whose path is that of a
     * registered list whose route takes no parameters. Its query is then read by that list's reader. A form
     * of the list's bar carries its address so, and a record's page is given it so.
     *
     * @param  ?string  $address  The text a page or a form was given, which nothing trusts.
     * @param  UrlGenerator  $urls  The site's routes, which give each list's path.
     * @return ?ListAddress Null for anything else.
     */
    public function at(?string $address, UrlGenerator $urls): ?ListAddress
    {
        if ($address === null || $address === '' || strlen($address) > ListAddress::LENGTH || ! str_starts_with($address, '/')
            || str_starts_with($address, '//') || str_contains($address, '\\') || preg_match('/[\x00-\x20\x7f]/', $address) === 1) {
            return null;
        }
        $parts = parse_url($address);
        if (! is_array($parts) || isset($parts['scheme']) || isset($parts['host']) || isset($parts['fragment'])) {
            return null;
        }
        foreach ($this->lists as $list) {
            if ($list->routeParameters === [] && ($parts['path'] ?? '') === $urls->route($list->routeName, [], false)) {
                parse_str($parts['query'] ?? '', $query);

                return new ListAddress($list, ListReader::read($list, $query), $address);
            }
        }

        return null;
    }
}
