<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Invoices;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/invoices/{invoiceId}/payment`: the form that records a payment made outside the system on
 * an invoice (docs/design.md PAY-12, W-15 step 1, recordExternalPayment): cash, a check or a bank
 * transfer, how much, the day it was received and a note. It pays the invoice's lines in their order,
 * and what it pays beyond what is owed is kept as credit. The API asks a recent reauthentication. It
 * makes one call, the invoice. A modal shows it; it is a page of its own with script off.
 */
final readonly class ShowRecordPayment
{
    /** The form's name on its page. */
    public const string FORM = 'externalPayment';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  IdempotencyKeys  $keys  The key the form carries.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private IdempotencyKeys $keys,
        private AdminResponses $pages,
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
        $this->access->token();
        $invoice = $this->pool->readInvoice($invoiceId)->answer();
        if ($invoice instanceof Refusal) {
            return $this->pages->refusedPage($invoice, 'readInvoice', 'Record a payment');
        }

        return new Response($this->views->make('admin.money.invoices.recordPayment', [
            'invoice' => $invoice,
            'idempotencyKey' => $this->keys->forForm($request, self::FORM),
        ])->render());
    }
}
