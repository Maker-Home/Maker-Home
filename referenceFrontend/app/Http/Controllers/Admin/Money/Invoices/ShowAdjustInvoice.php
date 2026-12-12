<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Invoices;

use App\ApiClient\ApiPool;
use App\ApiClient\LedgerInvoiceLine;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/invoices/{invoiceId}/lines/{lineId}/adjust`: the form that corrects one line of an invoice
 * (docs/design.md PAY-5, W-15 step 3, createInvoiceAdjustment): an amount waived, which forgives what is owed and
 * leaves the payer what the line was for, or a void, which takes the line, or part of it, back, and gives
 * back as credit what was paid of it beyond what it then stands at. It asks which, how much and why. The
 * line is never changed: the correction is a row of its own. The API asks a recent reauthentication. It
 * makes one call, the invoice. A modal shows it; it is a page of its own with script off.
 */
final readonly class ShowAdjustInvoice
{
    /** The form's name on its page. */
    public const string FORM = 'adjust';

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
     * @param  string  $lineId  The line's id, from the path.
     *
     * @throws NotFoundHttpException For a line the invoice does not have.
     */
    public function __invoke(Request $request, string $invoiceId, string $lineId): Response
    {
        $this->access->token();
        $invoice = $this->pool->readInvoice($invoiceId)->answer();
        if ($invoice instanceof Refusal) {
            return $this->pages->refusedPage($invoice, 'readInvoice', 'Adjust a line');
        }
        $line = array_find($invoice->lines, static fn (LedgerInvoiceLine $line): bool => $line->id === $lineId);
        if ($line === null) {
            throw new NotFoundHttpException;
        }

        return new Response($this->views->make('admin.money.invoices.adjust', [
            'invoice' => $invoice,
            'line' => $line,
            'idempotencyKey' => $this->keys->forForm($request, self::FORM),
        ])->render());
    }
}
