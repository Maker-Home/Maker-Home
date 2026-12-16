<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Taxes;

use App\ApiClient\InvoiceLineType;
use App\Services\Admin\AdminResponses;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Response;

/**
 * `GET /admin/taxes/line-types/{lineType}/edit`: the form that puts a type of invoice line in a tax class,
 * or in none (docs/design.md PAY-66, PAY-72, setLineTypeTaxClass), a form's own page that opens in a modal,
 * with on whose advice, which a taxed class needs. It says that a line already invoiced keeps the class it
 * was priced in. It makes one call, the table.
 */
final readonly class ShowSetLineTypeClass
{
    /** The form's name on its page. */
    public const string FORM = 'setLineTypeTaxClass';

    /**
     * @param  TaxForms  $forms  The table and the page.
     * @param  AdminResponses  $pages  The page for a type this frontend does not know.
     */
    public function __construct(
        private TaxForms $forms,
        private AdminResponses $pages,
    ) {}

    /**
     * The page.
     *
     * @param  string  $lineType  The type, from the path.
     */
    public function __invoke(string $lineType): Response
    {
        $type = InvoiceLineType::tryFrom($lineType);
        if ($type === null) {
            return $this->pages->shownRefusedPage(new ShownRefusal('notFound', 'There is no such type of line.'), 'Tax class');
        }
        $table = $this->forms->table('Tax class');
        if ($table instanceof Response) {
            return $table;
        }
        $current = null;
        foreach ($table->lineTypes as $row) {
            if ($row->lineType === $type) {
                $current = $row->taxClassKey;
            }
        }

        return $this->forms->page('admin.money.taxes.lineType', ['type' => $type, 'current' => $current, 'classes' => $table->classes, 'tableTag' => $table->etag]);
    }
}
