<?php

/*
 * The admin screens for integration keys (docs/design.md API-22, PRM-12, INT-14): the keys, making one,
 * one key, the form that changes it, revoking and replacing it; and revoking a person's personal token
 * from the page of keys (API-18). App\Providers\AdminKeysServiceProvider
 * adds the menu entry.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Keys\ChangeIntegrationKey;
use App\Http\Controllers\Admin\Keys\ListIntegrationKeys;
use App\Http\Controllers\Admin\Keys\MakeIntegrationKey;
use App\Http\Controllers\Admin\Keys\ReplaceIntegrationKey;
use App\Http\Controllers\Admin\Keys\RevokeIntegrationKey;
use App\Http\Controllers\Admin\Keys\RevokePersonalToken;
use App\Http\Controllers\Admin\Keys\ShowChangeIntegrationKey;
use App\Http\Controllers\Admin\Keys\ShowIntegrationKey;
use App\Http\Controllers\Admin\Keys\ShowNewIntegrationKey;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin/keys')->middleware(RequireSignIn::ALIAS)->name('admin.keys.')->group(function () use ($id): void {
    Route::get('/', ListIntegrationKeys::class)->name('index');
    Route::get('/new', ShowNewIntegrationKey::class)->name('new');
    Route::post('/', MakeIntegrationKey::class)->name('make');
    Route::get('/{integrationKeyId}', ShowIntegrationKey::class)->where('integrationKeyId', $id)->name('show');
    Route::get('/{integrationKeyId}/edit', ShowChangeIntegrationKey::class)->where('integrationKeyId', $id)->name('edit');
    Route::patch('/{integrationKeyId}', ChangeIntegrationKey::class)->where('integrationKeyId', $id)->name('change');
    Route::delete('/{integrationKeyId}', RevokeIntegrationKey::class)->where('integrationKeyId', $id)->name('revoke');
    Route::post('/{integrationKeyId}/replacements', ReplaceIntegrationKey::class)->where('integrationKeyId', $id)->name('replace');
    Route::delete('/people/{personId}/personalTokens/{personalTokenId}', RevokePersonalToken::class)->where(['personId' => $id, 'personalTokenId' => $id])->name('revokePersonalToken');
});
