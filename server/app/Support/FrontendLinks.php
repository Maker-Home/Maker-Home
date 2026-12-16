<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\SignInPages\FrontendHome;

/**
 * A link to a page of the reference frontend (docs/design.md POR-24; docs/codingStandards.md, Pages): the
 * origin of the first-party frontend on file (docs/design.md API-13, {@see FrontendHome}), read here and
 * nowhere else on the server, followed by one of {@see FrontendPaths} and its query. Every link the server
 * builds to the frontend is made here, so where the address comes from is decided in this one class.
 */
final readonly class FrontendLinks
{
    /**
     * @param  FrontendHome  $frontendHome  The first-party frontend on file.
     */
    public function __construct(private FrontendHome $frontendHome) {}

    /**
     * The links of the first-party frontend on file.
     *
     * @param  FrontendHome  $frontendHome  The first-party frontend on file.
     */
    public static function of(FrontendHome $frontendHome): self
    {
        return new self($frontendHome);
    }

    /**
     * The frontend's origin, with no `/` at its end, or an empty string where no first-party frontend is
     * on file.
     */
    public function base(): string
    {
        return $this->frontendHome->origin() ?? '';
    }

    /**
     * Whether a first-party frontend is on file, so a link to it can be made.
     */
    public function isSet(): bool
    {
        return $this->frontendHome->origin() !== null;
    }

    /**
     * A link to a page of the frontend: its address, the path, and the query where one is given.
     *
     * @param  string  $path  One of {@see FrontendPaths}, filled and followed by an id where it asks for one.
     * @param  array<string, string>  $query  The fields of the query, each encoded for an address.
     */
    public function to(string $path, array $query = []): string
    {
        return $this->base().$path.($query === [] ? '' : (str_contains($path, '?') ? '&' : '?').http_build_query($query, '', '&', PHP_QUERY_RFC3986));
    }
}
