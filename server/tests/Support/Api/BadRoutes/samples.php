<?php

/*
 * Routes that break the rules, for the route walk's own test: an operation declared twice, one that
 * lacks its reauthentication, a controller not named for its operation, a path parameter nothing resolves,
 * one that declares itself whole and takes its permission step off again, and each rule of the
 * declarations made where they apply: an operation of a Frontend folder and one that takes a secret
 * input, neither first-party only; one that keeps its own transactions and is not first-party, asks a
 * reauthentication or takes an idempotency key; a first-party operation that takes an idempotency key; a
 * first-party declaration given a value; a limit counted by target on a class that counts none, and one
 * counted by a field inside the input; a rate limit class given a second word that is not the one it takes; an idempotency key required where none is kept; an idempotency
 * key kept for an operation whose answer may be a stored file, and one kept on a PUT; a POST that makes a record
 * and keeps no idempotency, and one that keeps it whose answer carries a secret shown once; a write given the person its path
 * names that does not say it names them; a list with a filter that says nothing of what it reads; a page of a
 * list answered by an operation not named for a list, which takes none of the page's fields; and,
 * open to a personal token, an operation whose answer carries a secret and one that acts on the caller's own
 * sign-in; and the record's version tag declared on a GET, twice, outside its forms, and beside keeping its
 * own transactions; and an id that begins with a barred word; a POST to a collection that answers neither 201 nor 202, and a
 * DELETE that declares a field that is no secret input.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\CountTarget;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use App\Support\Api\OperationDeclarations;
use Illuminate\Support\Facades\Route;
use Tests\Support\Api\DeclarationSamples\AimTargets;
use Tests\Support\Api\DeclarationSamples\FrontendDeclared\ChangeSampleSecret;
use Tests\Support\Api\DeclarationSamples\FrontendDeclared\ReadSampleSignIn;
use Tests\Support\Api\DeclarationSamples\FrontendDeclared\SignInWithSample;
use Tests\Support\Api\DeclarationSamples\TakeSampleSecret;
use Tests\Support\Api\People\AimSample;
use Tests\Support\Api\People\ForgetSamplePerson;
use Tests\Support\Api\People\ListSampleFeedUrls;
use Tests\Support\Api\People\ListSamples;
use Tests\Support\Api\People\MakeSampleFeedUrl;
use Tests\Support\Api\People\ReadSampleMatches;
use Tests\Support\Api\People\ReadSamplePage;
use Tests\Support\Api\People\ReadSampleStatus;
use Tests\Unit\Contract\Samples\People\PutSketchPicture;
use Tests\Unit\Contract\Samples\People\ReadSketchPicture;

Route::get('/health', ReadSampleStatus::class)->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
Route::get('/health', ReadSampleStatus::class)->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckScope::none(),
]);
Route::get('/unplanned/{unplannedId}', ReadSampleStatus::class)->middleware([
    CheckPermission::byPath(resource: 'person'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/unguarded', ReadSampleStatus::class)->middleware([
    CheckPermission::byPath(resource: 'person'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
])->withoutMiddleware(CheckPermission::class);

$keyAlone = [CheckPermission::public(), RateLimit::using(RateLimitClass::SignIn), CheckReauthentication::using(Reauthentication::None), CheckScope::none()];
Route::get('/frontendFolder', ReadSampleSignIn::class)->middleware($keyAlone);
Route::post('/secretInput', TakeSampleSecret::class)->middleware($keyAlone);
Route::post('/ownTransactions', ReadSampleStatus::class)->middleware([...$keyAlone, OperationDeclarations::KEEPS_OWN_TRANSACTIONS]);
Route::post('/ownTransactionsWithReauthentication', ChangeSampleSecret::class)->middleware([
    CheckPermission::allPermissions(),
    RateLimit::using(RateLimitClass::SignIn),
    CheckReauthentication::using(Reauthentication::Each),
    CheckScope::using(TokenScope::Everything),
    OperationDeclarations::FIRST_PARTY_ONLY,
    OperationDeclarations::KEEPS_OWN_TRANSACTIONS,
]);
Route::post('/ownTransactionsWithKey', SignInWithSample::class)->middleware([...$keyAlone, OperationDeclarations::FIRST_PARTY_ONLY, OperationDeclarations::KEEPS_OWN_TRANSACTIONS, KeepIdempotency::class]);
Route::post('/firstPartyWithKey', SignInWithSample::class)->middleware([...$keyAlone, OperationDeclarations::FIRST_PARTY_ONLY, KeepIdempotency::class]);
Route::post('/firstPartyWithValue', SignInWithSample::class)->middleware([...$keyAlone, OperationDeclarations::FIRST_PARTY_ONLY.':maybe']);
Route::delete('/people/{personId}/sampleNotes', ForgetSamplePerson::class)->middleware([
    CheckPermission::byPath(resource: 'guardian'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/uncountedTarget', ReadSampleStatus::class)->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CountTarget::caller(),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
Route::get('/markedWithAnotherWord', ReadSampleStatus::class)->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading).',countsEverything',
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
Route::post('/keyNotKept', ReadSampleStatus::class)->middleware([...$keyAlone, RequireIdempotencyKey::class]);
Route::post('/nestedTarget', AimTargets::class)->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicWriting),
    CountTarget::field('price.amount'),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
Route::post('/keptFile', ReadSketchPicture::class)->middleware([
    CheckPermission::allPermissions(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    KeepIdempotency::class,
]);
Route::get('/samples', ListSamples::class)->middleware([
    CheckPermission::byPath(resource: 'personList'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/samplePages', ReadSamplePage::class)->middleware([
    CheckPermission::byPath(resource: 'personList'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/sampleFeedAddresses', MakeSampleFeedUrl::class)->middleware([
    CheckPermission::byPath(resource: 'person'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/sampleFeedAddressLists', ListSampleFeedUrls::class)->middleware([
    CheckPermission::byPath(resource: 'person'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/people/{personId}/sampleSignIns', ForgetSamplePerson::class)->middleware([
    CheckPermission::byPath(resource: 'signIn', onlyFor: [Relationship::Own]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/ifMatchOnRead', ReadSampleStatus::class)->middleware([...$keyAlone, RequireIfMatch::none(NoIfMatch::SafeToRepeat)]);
Route::post('/ifMatchTwice', ReadSampleStatus::class)->middleware([...$keyAlone, RequireIfMatch::of('sampleId'), RequireIfMatch::none(NoIfMatch::MakesRecord)]);
Route::post('/ifMatchOutOfForm', ReadSampleStatus::class)->middleware([...$keyAlone, RequireIfMatch::class.':none,whenever']);
Route::post('/ifMatchOwnTransactions', SignInWithSample::class)->middleware([...$keyAlone, OperationDeclarations::FIRST_PARTY_ONLY, OperationDeclarations::KEEPS_OWN_TRANSACTIONS, RequireIfMatch::of('signInState')]);
Route::put('/keptOnPut', ReadSampleStatus::class)->middleware([...$keyAlone, KeepIdempotency::class, RequireIfMatch::none(NoIfMatch::NamesNoRecord)]);
Route::post('/recordNotKept', ReadSampleStatus::class)->middleware([...$keyAlone, RequireIfMatch::none(NoIfMatch::MakesRecord)]);
Route::put('/sampleMadeByPut', ReadSampleStatus::class)->middleware([...$keyAlone, RequireIfMatch::none(NoIfMatch::MakesRecord)]);
Route::post('/sampleSet/merge', ReadSampleStatus::class)->middleware([...$keyAlone, RequireIfMatch::none(NoIfMatch::SetMember)]);
Route::patch('/sampleRepeated', ReadSampleStatus::class)->middleware([...$keyAlone, RequireIfMatch::none(NoIfMatch::SafeToRepeat)]);
Route::delete('/sampleNamed/current', ReadSampleStatus::class)->middleware([...$keyAlone, RequireIfMatch::none(NoIfMatch::NamesNoRecord)]);
Route::delete('/sampleCredential', ReadSampleStatus::class)->middleware([...$keyAlone, RequireIfMatch::none(NoIfMatch::OwnCredential)]);
Route::post('/sampleLastWrite', ReadSampleStatus::class)->middleware([...$keyAlone, RequireIfMatch::none(NoIfMatch::LastWriteWins)]);
Route::post('/sampleBarred', PutSketchPicture::class)->middleware([...$keyAlone, RequireIfMatch::none(NoIfMatch::NamesNoRecord)]);
Route::post('/sampleSecretsKept', MakeSampleFeedUrl::class)->middleware([
    CheckPermission::byPath(resource: 'person'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    KeepIdempotency::class,
]);
// A read that answers a list's items and no page.
Route::get('/sampleMatches', ReadSampleMatches::class)->middleware([
    CheckPermission::byPath(resource: 'person'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A POST to a collection that answers neither 201 nor 202, beside one that answers 201; a DELETE that declares fields, beside one whose one field is a secret input.
Route::post('/sampleRows', ReadSampleStatus::class)->middleware([...$keyAlone, RequireIfMatch::none(NoIfMatch::SetMember)]);
Route::post('/sampleRowsMade', ReadSampleStatus::class)->middleware([...$keyAlone, RequireIfMatch::none(NoIfMatch::SetMember), SetResponseStatus::using(201)]);
Route::delete('/samples/{sampleId}', AimSample::class)->middleware([...$keyAlone, RequireIfMatch::none(NoIfMatch::SetMember)]);
Route::delete('/sampleSecrets/{sampleId}', TakeSampleSecret::class)->middleware([...$keyAlone, RequireIfMatch::none(NoIfMatch::SetMember)]);
