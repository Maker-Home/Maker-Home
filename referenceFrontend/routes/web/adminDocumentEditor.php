<?php

/*
 * The page that proves the committed rich text and Markdown editor under the content security policy,
 * behind the sign-in door of every admin screen, served in the local and testing environments only: in
 * production neither route exists (App\Http\Controllers\Admin\DocumentEditor\ShowDocumentEditor,
 * SaveDocumentEditor). It has no menu entry, and is deleted when the page that edits a document's text
 * lands.
 */

declare(strict_types=1);

use App\Enums\EnvironmentName;
use App\Http\Controllers\Admin\DocumentEditor\SaveDocumentEditor;
use App\Http\Controllers\Admin\DocumentEditor\ShowDocumentEditor;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$environment = config('app.env');
if (EnvironmentName::fromVariable(is_string($environment) ? $environment : null)->servesDevelopmentPages()) {
    Route::prefix('admin/documentEditor')->middleware(RequireSignIn::ALIAS)->name('admin.')->group(function (): void {
        Route::get('/', ShowDocumentEditor::class)->name('documentEditor');
        Route::post('/', SaveDocumentEditor::class)->name('documentEditor.save');
    });
}
