<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Taxes;

use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Money\OrganizationDays;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Response;

/**
 * `GET /admin/taxes/classes/{taxClassKey}/rates/new`: the form that adds a rate to a tax class
 * (docs/design.md PAY-66, R343, addTaxRate), a form's own page that opens in a modal: the tax's name, its
 * rate as a percentage and the day it starts, today or later. It says that a rate is never edited: a new
 * one of the same name takes over from its day, and one for the same day corrects it. It makes one call,
 * the table.
 */
final readonly class ShowAddTaxRate
{
    /** The form's name on its page. */
    public const string FORM = 'addTaxRate';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  TaxForms  $forms  The table and the page.
     * @param  OrganizationDays  $days  Today, the first day offered.
     * @param  AdminResponses  $pages  The page for a class that is not in the table.
     */
    public function __construct(
        private CurrentPerson $access,
        private TaxForms $forms,
        private OrganizationDays $days,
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
        $table = $this->forms->table('Add a rate');
        if ($table instanceof Response) {
            return $table;
        }
        $class = TaxForms::classOf($table, $taxClassKey);
        if ($class === null) {
            return $this->pages->shownRefusedPage(new ShownRefusal('notFound', 'There is no such tax class.'), 'Add a rate');
        }

        return $this->forms->page('admin.money.taxes.addRate', ['class' => $class, 'today' => $this->days->today()]);
    }
}
