<?php

/*
 * The operations of the pages tag (docs/design.md CNT-1 to CNT-6): the pages for everyone and their files,
 * which anyone may read; the pages for a set of people and their files, read by the people in the set and
 * refused to anyone else with the set named; and every page with its versions and files, which the admins
 * who manage pages read, make, change, retire and attach files to. A personal token reads no page for a
 * set: it carries none of its person's roles (API-18), and a page for everyone needs no token at all.
 * Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\Pages\AddPageFile;
use App\Http\Controllers\Api\Pages\ChangePage;
use App\Http\Controllers\Api\Pages\CreatePage;
use App\Http\Controllers\Api\Pages\ListManagedPages;
use App\Http\Controllers\Api\Pages\ListPages;
use App\Http\Controllers\Api\Pages\ListPageVersions;
use App\Http\Controllers\Api\Pages\ListPublicPages;
use App\Http\Controllers\Api\Pages\ReadManagedPage;
use App\Http\Controllers\Api\Pages\ReadManagedPageFile;
use App\Http\Controllers\Api\Pages\ReadPage;
use App\Http\Controllers\Api\Pages\ReadPageFile;
use App\Http\Controllers\Api\Pages\ReadPageVersion;
use App\Http\Controllers\Api\Pages\ReadPublicPage;
use App\Http\Controllers\Api\Pages\ReadPublicPageFile;
use App\Http\Controllers\Api\Pages\RemovePageFile;
use App\Http\Controllers\Api\Pages\RetirePage;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use Illuminate\Support\Facades\Route;

Route::get('/publicPages', [ListPublicPages::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
Route::get('/publicPages/{pageId}', [ReadPublicPage::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
Route::get('/publicPages/{pageId}/files/{pageFileId}', [ReadPublicPageFile::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
Route::get('/pages', [ListPages::class, '__invoke'])->middleware([
    CheckPermission::ownRecords(Permission::MessagesPageRead),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/pages', [CreatePage::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesPageManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference),
    KeepIdempotency::class,
    // A page sent twice by a person's hand is made once (API-4).
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
]);
Route::get('/pages/{pageId}', [ReadPage::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesPageRead),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AudienceExcludes),
]);
Route::patch('/pages/{pageId}', [ChangePage::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesPageManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::PageRetired, RefusalCode::PageChangedSince),
]);
Route::delete('/pages/{pageId}', [RetirePage::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesPageManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/pages/{pageId}/files/{pageFileId}', [ReadPageFile::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesPageRead),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AudienceExcludes),
]);
// A file is put at its name, which is a path of its own shape: one id and one name are not one path.
Route::put('/pages/{pageId}/fileNames/{pageFileName}', [AddPageFile::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesPageManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::FileRefused, RefusalCode::PageRetired),
]);
Route::delete('/pages/{pageId}/files/{pageFileId}', [RemovePageFile::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesPageManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::PageRetired),
]);
Route::get('/managedPages', [ListManagedPages::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesPageViewAll),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/managedPages/{pageId}', [ReadManagedPage::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesPageViewAll),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/managedPages/{pageId}/files/{pageFileId}', [ReadManagedPageFile::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesPageViewAll),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/pages/{pageId}/versions', [ListPageVersions::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesPageViewAll),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/pages/{pageId}/versions/{pageVersionNumber}', [ReadPageVersion::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesPageViewAll),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
