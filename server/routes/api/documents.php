<?php

/*
 * The operations of the documents tag (docs/design.md CNT-1 to CNT-7): the documents for everyone and their files,
 * which anyone may read; the documents for a set of people and their files, read by the people in the set and
 * refused to anyone else with the set named; and every document with its versions and files, which the admins
 * who manage documents read, make, publish versions of, change, retire and attach files to. A personal token
 * reads no document for a set: it carries none of its person's roles (API-18), and a document for everyone
 * needs no token at all.
 * Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\Documents\AddDocumentFile;
use App\Http\Controllers\Api\Documents\ChangeDocument;
use App\Http\Controllers\Api\Documents\CreateDocument;
use App\Http\Controllers\Api\Documents\ListDocuments;
use App\Http\Controllers\Api\Documents\ListDocumentVersions;
use App\Http\Controllers\Api\Documents\ListManagedDocuments;
use App\Http\Controllers\Api\Documents\ListPublicDocuments;
use App\Http\Controllers\Api\Documents\PublishDocumentVersion;
use App\Http\Controllers\Api\Documents\ReadDocument;
use App\Http\Controllers\Api\Documents\ReadDocumentFile;
use App\Http\Controllers\Api\Documents\ReadDocumentVersion;
use App\Http\Controllers\Api\Documents\ReadManagedDocument;
use App\Http\Controllers\Api\Documents\ReadManagedDocumentFile;
use App\Http\Controllers\Api\Documents\ReadPublicDocument;
use App\Http\Controllers\Api\Documents\ReadPublicDocumentFile;
use App\Http\Controllers\Api\Documents\RemoveDocumentFile;
use App\Http\Controllers\Api\Documents\RetireDocument;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use Illuminate\Support\Facades\Route;

Route::get('/publicDocuments', [ListPublicDocuments::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
Route::get('/publicDocuments/{documentId}', [ReadPublicDocument::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
Route::get('/publicDocuments/{documentId}/files/{documentFileId}', [ReadPublicDocumentFile::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
Route::get('/documents', [ListDocuments::class, '__invoke'])->middleware([
    CheckPermission::ownRecords(Permission::MessagesDocumentRead),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/documents', [CreateDocument::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesDocumentManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference),
    KeepIdempotency::class,
    // A document sent twice by a person's hand is made once (API-4).
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
]);
Route::get('/documents/{documentId}', [ReadDocument::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesDocumentRead),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AudienceExcludes),
]);
Route::patch('/documents/{documentId}', [ChangeDocument::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesDocumentManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::DocumentRetired),
]);
Route::delete('/documents/{documentId}', [RetireDocument::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesDocumentManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/documents/{documentId}/files/{documentFileId}', [ReadDocumentFile::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesDocumentRead),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AudienceExcludes),
]);
// A file is put at its name, which is a path of its own shape: one id and one name are not one path.
Route::put('/documents/{documentId}/fileNames/{documentFileName}', [AddDocumentFile::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesDocumentManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::FileRefused, RefusalCode::DocumentRetired),
]);
Route::delete('/documents/{documentId}/files/{documentFileId}', [RemoveDocumentFile::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesDocumentManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::DocumentRetired),
]);
Route::get('/managedDocuments', [ListManagedDocuments::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesDocumentViewAll),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/managedDocuments/{documentId}', [ReadManagedDocument::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesDocumentViewAll),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/managedDocuments/{documentId}/files/{documentFileId}', [ReadManagedDocumentFile::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesDocumentViewAll),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/documents/{documentId}/versions', [ListDocumentVersions::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesDocumentViewAll),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/documents/{documentId}/versions', [PublishDocumentVersion::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesDocumentManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::DocumentRetired, RefusalCode::DocumentChangedSince),
    KeepIdempotency::class,
    // A version sent twice by a person's hand is written once (API-4).
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
]);
Route::get('/documents/{documentId}/versions/{documentVersionNumber}', [ReadDocumentVersion::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesDocumentViewAll),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
