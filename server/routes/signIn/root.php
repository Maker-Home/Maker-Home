<?php

/*
 * The server's root, `/` (docs/design.md API-13): it sends a browser to the first-party frontend's home,
 * and is not found while none is registered. Outside the `signIn` prefix, it passes through the first
 * three steps of the pages' layer alone (SignInPagesGroup::BEFORE_SESSION): the pages' own headers, a
 * refusal answered as a page, and the limit by source. Never the browser's session, which would save a
 * session, set its cookie and keep `/` as the previous address.
 */

declare(strict_types=1);

use App\Http\Controllers\SignIn\RootPage;
use App\Http\Middleware\SignInPages\SignInPagesGroup;
use Illuminate\Support\Facades\Route;

Route::middleware(SignInPagesGroup::BEFORE_SESSION)->get('/', RootPage::class);
