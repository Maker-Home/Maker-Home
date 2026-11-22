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
use App\Http\Middleware\RequireIfMatch;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\PathRecords;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Tests\Support\Api\Operations\RenameHeldThing;
use Tests\Support\Api\Operations\RenameThing;
use Tests\Support\Api\Operations\RunAgainScript;

/**
 * The operation that renames a thing of the audit tests ({@see RenameThing}), registered as a part registers
 * its own, with the resolver of `thingId` and the script it follows, and beside it the same rename of a thing
 * held by a record of the path that is not a model ({@see RenameHeldThing}), which takes its `If-Match`.
 */
final class RunAgainOperations
{
    /** The operation's path, before the thing's id. */
    public const string PATH = '/api/v1/runAgainThings/';

    /** The path of the rename of a held thing, before the thing's id. */
    public const string HELD_PATH = '/api/v1/runAgainHeldThings/';

    /**
     * Register the operations on an application, asking a reauthentication of a type.
     *
     * @param  Application  $app  The application.
     * @param  Reauthentication  $reauthentication  What the operations ask.
     */
    public static function register(Application $app, Reauthentication $reauthentication = Reauthentication::None): RunAgainScript
    {
        $script = new RunAgainScript;
        $app->instance(RunAgainScript::class, $script);
        $paths = $app->make(PathRecords::class);
        $paths->register('thingId', static fn (): ThingPathResolver => new ThingPathResolver);
        $paths->register('heldThingId', static fn (): HeldThingPathResolver => new HeldThingPathResolver);
        $paths->registerAnswer('heldThingId', static fn (): HeldThingLockAnswer => new HeldThingLockAnswer($script));
        $declarations = [
            CheckPermission::using(Permission::MembersPersonUpdate),
            RateLimit::using(RateLimitClass::Admin),
            CheckReauthentication::using($reauthentication),
            CheckScope::using(TokenScope::Everything),
            KeepIdempotency::class,
            DeclareRefusals::using(RefusalCode::InChargeElsewhere),
        ];
        Route::prefix('api/v1')->middleware(OperationDeclarations::GROUP)->group(static function () use ($declarations): void {
            Route::post('/runAgainThings/{thingId}', RenameThing::class)->middleware($declarations);
            Route::post('/runAgainHeldThings/{heldThingId}', RenameHeldThing::class)->middleware([...$declarations, RequireIfMatch::of('heldThingId')]);
        });

        return $script;
    }
}
