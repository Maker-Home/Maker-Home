<?php

/*
 * The operations of the invoice adjustments tag (docs/design.md PAY-5, P7): a void or an amount waived of a line
 * of an invoice, made as a record of its own beside the line. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\InvoiceAdjustments\CreateInvoiceAdjustment;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

Route::post('/invoices/{invoiceId}/adjustments', [CreateInvoiceAdjustment::class, '__invoke'])->middleware([
    // Its answer is the adjustment, which names nobody, so it names the payer of the invoice the caller must see.
    CheckPermission::byPath(resource: 'invoiceAdjustment', namingPerson: [VisibilityClass::Money, VisibilityClass::Name]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::CurrencyRefused, RefusalCode::NothingOwed, RefusalCode::RefundUnderWay, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A repeat sent without a key would move the money twice (PAY-16).
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
