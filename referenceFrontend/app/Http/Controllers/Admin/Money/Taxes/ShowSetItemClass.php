<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Taxes;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use Illuminate\Http\Response;

/**
 * `GET /admin/taxes/items/{itemId}/edit`: the form that sets an item's lines apart in a tax class,
 * or puts them back in the class of extra items (docs/design.md PAY-67, PAY-72, setItemTaxClass), a
 * form's own page that opens in a modal, with on whose advice, which a taxed class needs. It makes two
 * calls, the item, for its name and its class, and the table.
 */
final readonly class ShowSetItemClass
{
    /** The form's name on its page. */
    public const string FORM = 'setItemTaxClass';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  TaxForms  $forms  The table and the page.
     * @param  AdminResponses  $pages  The page when the API refuses.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private TaxForms $forms,
        private AdminResponses $pages,
    ) {}

    /**
     * The page.
     *
     * @param  string  $itemId  The item's id, from the path.
     */
    public function __invoke(string $itemId): Response
    {
        $this->access->token();
        $item = $this->pool->readItem($itemId)->answer();
        if ($item instanceof Refusal) {
            return $this->pages->refusedPage($item, 'readItem', 'Tax class');
        }
        $table = $this->forms->table('Tax class');
        if ($table instanceof Response) {
            return $table;
        }

        return $this->forms->page('admin.money.taxes.item', ['item' => $item, 'classes' => $table->classes]);
    }
}
