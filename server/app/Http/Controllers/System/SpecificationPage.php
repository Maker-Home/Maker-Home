<?php

declare(strict_types=1);

namespace App\Http\Controllers\System;

use App\Services\System\Specification;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * The published specification as a page a person reads (docs/design.md API-9): every operation by tag,
 * with what it declares, and a link to the contract itself as JSON. Not an operation of the API.
 *
 * The page carries a content security policy that allows nothing but itself: no script at all, from any
 * host, and no style from anywhere else; it needs neither.
 */
final readonly class SpecificationPage
{
    /** The page's content security policy. */
    public const string POLICY = "default-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    /**
     * @param  Specification  $specification  The published contract.
     * @param  Factory  $views  Renders the page.
     */
    public function __construct(
        private Specification $specification,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @throws \RuntimeException When the contract cannot be read.
     */
    public function __invoke(): Response
    {
        $page = $this->views->make('system.specification', ['outline' => $this->specification->outline()])->render();

        return new Response($page, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Security-Policy' => self::POLICY,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
