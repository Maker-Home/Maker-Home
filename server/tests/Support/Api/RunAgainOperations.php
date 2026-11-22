<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\PathRecords;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Tests\Support\Api\Operations\RenameThing;
use Tests\Support\Api\Operations\RunAgainScript;

/**
 * The operation that renames a thing of the audit tests ({@see RenameThing}), registered as a part registers
 * its own, with the resolver of `thingId` and the script it follows.
 */
final class RunAgainOperations
{
    /** The operation's path, before the thing's id. */
    public const string PATH = '/api/v1/runAgainThings/';

    /**
     * Register the operation on an application, asking a reauthentication of a type.
     *
     * @param  Application  $app  The application.
     * @param  Reauthentication  $reauthentication  What the operation asks.
     */
    public static function register(Application $app, Reauthentication $reauthentication = Reauthentication::None): RunAgainScript
    {
        $script = new RunAgainScript;
        $app->instance(RunAgainScript::class, $script);
        $app->make(PathRecords::class)->register('thingId', static fn (): ThingPathResolver => new ThingPathResolver);
        Route::prefix('api/v1')->middleware(OperationDeclarations::GROUP)->group(static function () use ($reauthentication): void {
            Route::post('/runAgainThings/{thingId}', RenameThing::class)->middleware([
                CheckPermission::using(Permission::MembersPersonUpdate),
                RateLimit::using(RateLimitClass::Admin),
                CheckReauthentication::using($reauthentication),
                CheckScope::using(TokenScope::Everything),
                KeepIdempotency::class,
                DeclareRefusals::using(RefusalCode::InChargeElsewhere),
            ]);
        });

        return $script;
    }
}
