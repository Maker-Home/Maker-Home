<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Taxes;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\TaxClass;
use App\ApiClient\TaxTable;
use App\Services\Admin\AdminResponses;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * What the tax table's forms share (docs/design.md PAY-66, PAY-72): the table read once for a form's page,
 * the class a path names in it, the advice typed, and the key a new class is given, made from its name,
 * since a person never types a key. A form's page is drawn by {@see self::page()}.
 */
final readonly class TaxForms
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The tax table, or the page that says it was refused.
     *
     * @param  string  $title  The form's title, for a refused page.
     */
    public function table(string $title): TaxTable|Response
    {
        $table = $this->pool->readTaxTable()->answer();

        return $table instanceof Refusal ? $this->pages->refusedPage($table, 'readTaxTable', $title) : $table;
    }

    /**
     * A form's page.
     *
     * @param  view-string  $view  The view.
     * @param  array<string, mixed>  $data  What it draws.
     */
    public function page(string $view, array $data): Response
    {
        return new Response($this->views->make($view, $data)->render());
    }

    /**
     * The class of the table under a key.
     *
     * @param  TaxTable  $table  The table.
     * @param  string  $key  The key.
     */
    public static function classOf(TaxTable $table, string $key): ?TaxClass
    {
        foreach ($table->classes as $class) {
            if ($class->key === $key) {
                return $class;
            }
        }

        return null;
    }

    /**
     * The advice typed, where any was.
     *
     * @param  Request  $request  The form.
     */
    public static function advice(Request $request): ?string
    {
        $typed = trim(FormInput::text($request, 'advisedBy'));

        return $typed === '' ? null : $typed;
    }

    /**
     * The key a new class is given: its name's letters and digits, the first word in lower case and each
     * after it capitalized, `Goods taken home` as `goodsTakenHome`, with a number after it where a class
     * holds that key already.
     *
     * @param  string  $name  The class's name.
     * @param  list<string>  $taken  The keys of the classes there are.
     * @return ?string The key; null where the name holds no letter to begin one.
     */
    public static function keyFor(string $name, array $taken): ?string
    {
        $words = preg_split('/[^A-Za-z0-9]+/', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $key = '';
        foreach ($words as $place => $word) {
            $key .= $place === 0 ? strtolower($word) : ucfirst(strtolower($word));
        }
        $key = lcfirst((string) preg_replace('/^[0-9]+/', '', $key));
        if ($key === '') {
            return null;
        }
        $key = substr($key, 0, 36);
        $candidate = $key;
        for ($number = 2; in_array($candidate, $taken, true); $number++) {
            $candidate = $key.$number;
        }

        return $candidate;
    }
}
