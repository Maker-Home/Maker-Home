<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Taxes;

use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Response;

/**
 * `GET /admin/taxes/classes/{taxClassKey}/edit`: the form that edits a tax class (docs/design.md PAY-66,
 * PAY-72, changeTaxClass), a form's own page that opens in a modal: its name, whether its lines are taxed,
 * and on whose advice, which a taxed class needs. It says a class is switched to taxed only once it has a
 * rate. It makes one call, the table.
 */
final readonly class ShowEditTaxClass
{
    /** The form's name on its page. */
    public const string FORM = 'editTaxClass';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  TaxForms  $forms  The table and the page.
     * @param  AdminResponses  $pages  The page for a class that is not in the table.
     */
    public function __construct(
        private CurrentPerson $access,
        private TaxForms $forms,
        private AdminResponses $pages,
    ) {}

    /**
     * The page.
     *
     * @param  string  $taxClassKey  The class's key, from the path.
     */
    public function __invoke(string $taxClassKey): Response
    {
        $this->access->token();
        $table = $this->forms->table('Edit the tax class');
        if ($table instanceof Response) {
            return $table;
        }
        $class = TaxForms::classOf($table, $taxClassKey);
        if ($class === null) {
            return $this->pages->shownRefusedPage(new ShownRefusal('notFound', 'There is no such tax class.'), 'Edit the tax class');
        }

        return $this->forms->page('admin.money.taxes.editClass', ['class' => $class]);
    }
}
