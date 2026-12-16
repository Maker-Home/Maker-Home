<?php

/*
 * The admin's API documentation page (docs/design.md API-9): the contract of the server drawn in the
 * committed viewer, and the contract itself, which the page reads from the frontend's own address.
 * App\Providers\AdminApiDocumentationServiceProvider adds the menu entry.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\ApiDocumentation\ReadApiDocumentationContract;
use App\Http\Controllers\Admin\ApiDocumentation\ShowApiDocumentation;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/api-documentation')->middleware(RequireSignIn::ALIAS)->name('admin.')->group(function (): void {
    Route::get('/', ShowApiDocumentation::class)->name('apiDocumentation');
    Route::get('/openapi.json', ReadApiDocumentationContract::class)->name('apiDocumentation.contract');
});
