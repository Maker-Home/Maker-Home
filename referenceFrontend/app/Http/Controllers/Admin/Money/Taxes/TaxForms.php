<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Taxes;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\TaxClass;
use App\ApiClient\TaxClassList;
use App\ApiClient\TaxTable;
use App\Services\Admin\AdminResponses;
use App\Support\Admin\FormInput;
use App\Support\Api\WholeList;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * What the tax table's forms share (PAY-66, PAY-72): the table and its classes read once for a form's page,
 * the class a path names among them, the advice typed, and the key a new class is given, made from its name,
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
     * The tax classes, by their key, or the page that says they were refused.
     *
     * @param  string  $title  The form's title, for a refused page.
     * @return list<TaxClass>|Response
     */
    public function classes(string $title): array|Response
    {
        $classes = self::every($this->pool, $this->pool->listTaxClasses());

        return $classes instanceof Refusal ? $this->pages->refusedPage($classes, 'listTaxClasses', $title) : $classes;
    }

    /**
     * The tax table and its classes, read together, or the page that says one was refused.
     *
     * @param  string  $title  The form's title, for a refused page.
     * @return array{TaxTable, list<TaxClass>}|Response
     */
    public function tableAndClasses(string $title): array|Response
    {
        $askedTable = $this->pool->readTaxTable();
        $askedClasses = $this->pool->listTaxClasses();
        $this->pool->send();
        $table = $askedTable->answer();
        if ($table instanceof Refusal) {
            return $this->pages->refusedPage($table, 'readTaxTable', $title);
        }
        $classes = self::every($this->pool, $askedClasses);

        return $classes instanceof Refusal ? $this->pages->refusedPage($classes, 'listTaxClasses', $title) : [$table, $classes];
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
     * Every tax class, read page after page from the first: a form offers every class there is.
     *
     * @param  ApiPool  $pool  The request's reads.
     * @param  PendingCall<TaxClassList>  $first  The first page, asked.
     * @return list<TaxClass>|Refusal
     */
    public static function every(ApiPool $pool, PendingCall $first): array|Refusal
    {
        return WholeList::every($first, static fn (string $cursor): PendingCall => $pool->listTaxClasses($cursor), static fn (TaxClassList $page): array => [$page->items, $page->nextCursor]);
    }

    /**
     * The class under a key, among the classes.
     *
     * @param  list<TaxClass>  $classes  The classes.
     * @param  string  $key  The key.
     */
    public static function classOf(array $classes, string $key): ?TaxClass
    {
        foreach ($classes as $class) {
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
