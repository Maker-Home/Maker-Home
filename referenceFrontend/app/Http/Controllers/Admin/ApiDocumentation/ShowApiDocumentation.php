<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ApiDocumentation;

use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/api-documentation`: the API's contract drawn in the committed viewer (docs/design.md API-9).
 * The page calls no operation of its own when it opens (R582): the viewer reads the contract in the
 * browser from {@see ReadApiDocumentationContract}, on the frontend's own address. Its content security
 * policy is the page's own (App\Support\Admin\ApiDocumentationPage).
 */
final readonly class ShowApiDocumentation
{
    /**
     * @param  Factory  $views  Blade.
     */
    public function __construct(private Factory $views) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        return new Response($this->views->make('admin.apiDocumentation.show')->render());
    }
}
