<?php

/*
 * The operations of the documents tag (docs/design.md CNT-1 to CNT-7): one list, one read and one read of a
 * file, which anyone may call and which answer each caller the documents they may read (API-25); and the
 * versions of every document, with each version's PDF and files, which whoever may read the document reads, and
 * one version its signer too; and the documents the admins who manage documents make, publish versions of, delete a version nobody signed of, change, retire and attach files to; and whether a document must
 * be signed, which the admins who manage agreements set, and who alone write a document that must be signed
 * (CNT-7, AGR-1). Each write that changes a document or acts on the text a person read takes the document's
 * version tag in If-Match (API-26); making one, and adding a file to its set of files or taking one from it,
 * take none. A personal token reads a document as its person does (API-18), and a document for everyone
 * needs no token at all.
 * Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Documents\AddDocumentFile;
use App\Http\Controllers\Api\Documents\ChangeDocument;
use App\Http\Controllers\Api\Documents\ClearDocumentSigning;
use App\Http\Controllers\Api\Documents\CreateDocument;
use App\Http\Controllers\Api\Documents\DeleteDocumentVersion;
use App\Http\Controllers\Api\Documents\ListDocuments;
use App\Http\Controllers\Api\Documents\ListDocumentVersions;
use App\Http\Controllers\Api\Documents\PublishDocumentVersion;
use App\Http\Controllers\Api\Documents\ReadDocument;
use App\Http\Controllers\Api\Documents\ReadDocumentFile;
use App\Http\Controllers\Api\Documents\ReadDocumentNeighbors;
use App\Http\Controllers\Api\Documents\ReadDocumentVersion;
use App\Http\Controllers\Api\Documents\ReadDocumentVersionFile;
use App\Http\Controllers\Api\Documents\ReadDocumentVersionPdf;
use App\Http\Controllers\Api\Documents\RemoveDocumentFile;
use App\Http\Controllers\Api\Documents\RetireDocument;
use App\Http\Controllers\Api\Documents\SetDocumentSigning;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

Route::get('/documents', [ListDocuments::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('messages.document.view', AlsoAsks::builtIn('messages.document.mine.view', Relationship::Audience)),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
Route::post('/documents', [CreateDocument::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A document sent twice by a person's hand is made once (API-4).
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/documents/{documentId}', [ReadDocument::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('messages.document.view', AlsoAsks::builtIn('messages.document.mine.view', Relationship::Audience)),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::AudienceExcludes, RefusalCode::PermissionMissing, RefusalCode::ScopeExcludes),
]);
// A document's place in the list of documents, read as the list is: its filters, the document the path names
// refused as reading it refuses it, and only the documents the list gives the caller beside it (ADM-1).
Route::get('/documents/{documentId}/neighbors', [ReadDocumentNeighbors::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('messages.document.view', AlsoAsks::builtIn('messages.document.mine.view', Relationship::Audience)),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::AudienceExcludes, RefusalCode::PermissionMissing, RefusalCode::ScopeExcludes),
]);
Route::patch('/documents/{documentId}', [ChangeDocument::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::AgreementManager, Relationship::CertificationSteward]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::DocumentRetired),
    RequireIfMatch::of('documentId'),
]);
Route::delete('/documents/{documentId}', [RetireDocument::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::AgreementManager]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::DocumentInUse, RefusalCode::Unavailable),
    RequireIfMatch::of('documentId'),
]);
Route::get('/documents/{documentId}/files/{documentFileId}', [ReadDocumentFile::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('messages.document.view', AlsoAsks::builtIn('messages.document.mine.view', Relationship::Audience)),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::AudienceExcludes, RefusalCode::PermissionMissing, RefusalCode::ScopeExcludes),
]);
// A file is put at its name, which is a path of its own shape: one id and one name are not one path.
Route::put('/documents/{documentId}/fileNames/{documentFileName}', [AddDocumentFile::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'document', alsoFor: [Relationship::AgreementManager, Relationship::CertificationSteward]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::FileRefused, RefusalCode::DocumentRetired, RefusalCode::DocumentIsLink, RefusalCode::Unavailable),
    // A file put at a name the document has replaces what was shown, and takes the document's tag (API-26).
    RequireIfMatch::of('documentFileName'),
]);
Route::delete('/documents/{documentId}/files/{documentFileId}', [RemoveDocumentFile::class, '__invoke'])->middleware([
    CheckPermission::partOf('document', alsoFor: [Relationship::AgreementManager, Relationship::CertificationSteward]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::DocumentRetired, RefusalCode::Unavailable),
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
// Whether a document must be signed is set by whoever manages agreements, and by nobody else (CNT-7, AGR-1).
Route::put('/documents/{documentId}/signing', [SetDocumentSigning::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'documentSigning'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::DocumentRetired, RefusalCode::DocumentIsLink, RefusalCode::AudienceExcludes, RefusalCode::ScopeExcludes, RefusalCode::Unavailable),
    RequireIfMatch::of('documentId'),
]);
Route::delete('/documents/{documentId}/signing', [ClearDocumentSigning::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'documentSigning'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::DocumentRetired, RefusalCode::DocumentIsPdf, RefusalCode::DocumentInUse),
    RequireIfMatch::of('documentId'),
]);
// A document's versions are read by whoever may read the document now, and the controller refuses anyone else as
// reading the document refuses them (CNT-4, AGR-1).
Route::get('/documents/{documentId}/versions', [ListDocumentVersions::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('messages.document.view', AlsoAsks::builtIn('messages.document.mine.view', Relationship::Audience)),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::AudienceExcludes, RefusalCode::PermissionMissing, RefusalCode::ScopeExcludes),
]);
Route::post('/documents/{documentId}/versions', [PublishDocumentVersion::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'documentVersion', alsoFor: [Relationship::AgreementManager, Relationship::CertificationSteward]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::DocumentRetired, RefusalCode::Unavailable, RefusalCode::FileRefused, RefusalCode::DocumentNotAgreement),
    KeepIdempotency::class,
    // A version sent twice by a person's hand is written once (API-4).
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    RequireIfMatch::of('documentId'),
]);
// One version is read by whoever reads the document's versions, and by a person who signed it (CNT-4, CNT-7, AGR-1).
Route::get('/documents/{documentId}/versions/{documentVersionNumber}', [ReadDocumentVersion::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('messages.document.view', AlsoAsks::builtIn('messages.document.mine.view', Relationship::Audience)),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::AudienceExcludes, RefusalCode::PermissionMissing, RefusalCode::ScopeExcludes),
]);
// A version nobody has signed and that is not current is deleted by whoever holds the delete of versions, built in
// as publishing one is for whoever manages agreements and a certification's stewards; a signed one never is
// (AGR-1). Taking it from the document's versions leaves the version the document stands at, and its tag, as
// they were.
Route::delete('/documents/{documentId}/versions/{documentVersionNumber}', [DeleteDocumentVersion::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'documentVersion', alsoFor: [Relationship::AgreementManager, Relationship::CertificationSteward]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::DocumentRetired, RefusalCode::DocumentVersionCurrent, RefusalCode::DocumentVersionSigned),
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
// A version given as a PDF is read by whoever reads the version, and by nobody else (AGR-1, AGR-2).
Route::get('/documents/{documentId}/versions/{documentVersionNumber}/pdf', [ReadDocumentVersionPdf::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('messages.document.view', AlsoAsks::builtIn('messages.document.mine.view', Relationship::Audience)),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::AudienceExcludes, RefusalCode::PermissionMissing, RefusalCode::ScopeExcludes),
]);
// A file as a version held it is read by whoever reads the version, and by nobody else (CNT-4, SEC-10).
Route::get('/documents/{documentId}/versions/{documentVersionNumber}/files/{documentFileId}', [ReadDocumentVersionFile::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('messages.document.view', AlsoAsks::builtIn('messages.document.mine.view', Relationship::Audience)),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::AudienceExcludes, RefusalCode::PermissionMissing, RefusalCode::ScopeExcludes, RefusalCode::Unavailable),
]);
