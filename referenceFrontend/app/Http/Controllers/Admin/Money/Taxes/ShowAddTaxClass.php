<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Taxes;

use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/taxes/classes/new`: the form that adds a class to the tax table (docs/design.md PAY-66,
 * changeTaxClass), a form's own page that opens in a modal. It asks the class's name; a new class is not
 * taxed, and the page says a rate is added to it first and it is switched to taxed after.
 */
final readonly class ShowAddTaxClass
{
    /** The form's name on its page. */
    public const string FORM = 'addTaxClass';

    /**
     * @param  Factory  $views  Blade.
     */
    public function __construct(private Factory $views) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        return new Response($this->views->make('admin.money.taxes.addClass')->render());
    }
}
