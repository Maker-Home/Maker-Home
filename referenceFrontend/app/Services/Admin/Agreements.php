<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\Agreement;
use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;

/**
 * One agreement by its key, for the admin pages that change it, publish a version of it or show one
 * (docs/design.md AGR-1), and whether joining asks any agreement, for the join pages' steps before a
 * joining is started. The API reads agreements only as a list, so the list is read until the key is
 * found, up to {@see MOST_PAGES} pages; a site keeps a few agreements, so one page is the usual.
 */
final readonly class Agreements
{
    /** The most pages read to find one agreement. */
    public const int MOST_PAGES = 5;

    /** The agreements on one page read. */
    private const int PAGE_SIZE = 200;

    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(private ApiClient $api) {}

    /**
     * The agreement of a key.
     *
     * @param  string  $key  Its key, from the address.
     * @return Agreement|Refusal|null Null where no agreement has the key.
     */
    public function find(string $key): Agreement|Refusal|null
    {
        $cursor = null;
        $pages = 0;
        do {
            $page = $this->api->listAgreements($cursor, self::PAGE_SIZE);
            if ($page instanceof Refusal) {
                return $page;
            }
            foreach ($page->items as $agreement) {
                if ($agreement->key === $key) {
                    return $agreement;
                }
            }
            $cursor = $page->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < self::MOST_PAGES);

        return null;
    }

    /**
     * Whether a membership that begins on a day is held until an agreement is signed: whether any
     * agreement holds memberships from that day or before, as listAgreements answers (MEM-4). Joining
     * asks each such agreement of a visitor; before a joining is started, this is what the join pages
     * say it asks.
     *
     * @param  string  $day  The day, year-month-day, in the organization's time zone.
     * @return bool True also where the list cannot be read, so the steps never leave out a signing.
     */
    public function holdMembershipsOn(string $day): bool
    {
        $cursor = null;
        $pages = 0;
        do {
            $page = $this->api->listAgreements($cursor, self::PAGE_SIZE);
            if ($page instanceof Refusal) {
                return true;
            }
            foreach ($page->items as $agreement) {
                if ($agreement->holdsMembershipsFrom !== null && $agreement->holdsMembershipsFrom <= $day) {
                    return true;
                }
            }
            $cursor = $page->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < self::MOST_PAGES);

        return $cursor !== null;
    }
}
