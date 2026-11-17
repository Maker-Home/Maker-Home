<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Taxes;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use Illuminate\Http\Response;

/**
 * `GET /admin/taxes/services/{serviceId}/edit`: the form that sets a service's lines apart in a tax class,
 * or puts them back in the class of extra services (docs/design.md PAY-67, PAY-72, setServiceTaxClass), a
 * form's own page that opens in a modal, with on whose advice, which a taxed class needs. It makes two
 * calls, the service, for its name and its class, and the table.
 */
final readonly class ShowSetServiceClass
{
    /** The form's name on its page. */
    public const string FORM = 'setServiceTaxClass';

    /**
     * @param  ApiClient  $api  The API.
     * @param  TaxForms  $forms  The table and the page.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     */
    public function __construct(
        private ApiClient $api,
        private TaxForms $forms,
        private AdminAnswers $pages,
    ) {}

    /**
     * The page.
     *
     * @param  string  $serviceId  The service's id, from the path.
     */
    public function __invoke(string $serviceId): Response
    {
        $service = $this->api->readService($serviceId);
        if ($service instanceof Refusal) {
            return $this->pages->refusedPage($service, 'readService', 'Tax class');
        }
        $table = $this->forms->table('Tax class');
        if ($table instanceof Response) {
            return $table;
        }

        return $this->forms->page('admin.money.taxes.service', ['service' => $service, 'classes' => $table->classes]);
    }
}
