<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Invoices;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/invoices/{invoiceId}/payment`: the form that records a payment made outside the system on
 * an invoice (docs/design.md PAY-12, W-15 step 1, recordOutsidePayment): cash, a check or a bank
 * transfer, how much, the day it was received and a note. It pays the invoice's lines in their order,
 * and what it pays beyond what is owed is kept as credit. The API asks a recent reauthentication. It
 * makes one call, the invoice. A modal shows it; it is a page of its own with script off.
 */
final readonly class ShowRecordPayment
{
    /** The form's name on its page. */
    public const string FORM = 'outsidePayment';

    /**
     * @param  ApiClient  $api  The API.
     * @param  IdempotencyKeys  $keys  The key the form carries.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private IdempotencyKeys $keys,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request.
     * @param  string  $invoiceId  The invoice's id, from the path.
     */
    public function __invoke(Request $request, string $invoiceId): Response
    {
        $invoice = $this->api->readInvoice($invoiceId);
        if ($invoice instanceof Refusal) {
            return $this->pages->refusedPage($invoice, 'readInvoice', 'Record a payment');
        }

        return new Response($this->views->make('admin.money.invoices.recordPayment', [
            'invoice' => $invoice,
            'idempotencyKey' => $this->keys->forForm($request, self::FORM),
        ])->render());
    }
}
