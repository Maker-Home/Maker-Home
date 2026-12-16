<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Signing;

use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * The page a code or a link to sign answers with, at its own address or the request's page, when it no longer
 * works (docs/design.md AGR-6): it ran out, it was signed through already, it was never one. It calls nothing.
 */
final readonly class ShowSigningNotWorking
{
    /** The page's title. */
    public const string TITLE = 'This no longer works';

    /** What the person does. */
    public const string WHAT_TO_DO = 'Ask your instructor for a new code.';

    /**
     * @param  Factory  $views  Blade.
     */
    public function __construct(private Factory $views) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        return new Response($this->views->make('public.signing.notWorking')->render());
    }
}
