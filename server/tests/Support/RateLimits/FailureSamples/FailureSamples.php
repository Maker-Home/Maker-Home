<?php

declare(strict_types=1);

namespace Tests\Support\RateLimits\FailureSamples;

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use App\Support\Api\OperationDeclarations;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Route;

/**
 * The failure sample, registered once for every rate limit class at `POST /api/v1/failureSamples/<class>`,
 * a public operation of that class that takes one word and answers as its script says, and again at
 * `POST /api/v1/failureSamples/marked/<class>`, declared to count the answers it marks as failures.
 */
final class FailureSamples
{
    /** The codes the sample may answer beyond the layer's own. */
    public const array DECLARED = [RefusalCode::LastSystemAdmin, RefusalCode::InChargeElsewhere, RefusalCode::Unavailable, RefusalCode::Unexpected, RefusalCode::IfMatchNeeded, RefusalCode::ChangedSinceRead];

    /**
     * Register the routes and the script on an application.
     *
     * @param  Application  $app  The test's application.
     */
    public static function register(Application $app): FailureScript
    {
        $script = new FailureScript;
        $app->instance(FailureScript::class, $script);
        Route::prefix('api/v1')->middleware(OperationDeclarations::GROUP)->group(static function (): void {
            foreach (RateLimitClass::cases() as $class) {
                Route::post('/failureSamples/'.$class->value, RespondAsScripted::class)->middleware([
                    CheckPermission::public(),
                    RateLimit::using($class),
                    CheckReauthentication::using(Reauthentication::None),
                    CheckScope::none(),
                    DeclareRefusals::using(...self::DECLARED),
                ]);
                Route::post('/failureSamples/marked/'.$class->value, RespondAsScripted::class)->middleware([
                    CheckPermission::public(),
                    RateLimit::countingMarkedResponses($class),
                    CheckReauthentication::using(Reauthentication::None),
                    CheckScope::none(),
                    DeclareRefusals::using(...self::DECLARED),
                ]);
            }
        });

        return $script;
    }

    /**
     * The path of the sample of a class.
     *
     * @param  RateLimitClass  $class  The class.
     */
    public static function path(RateLimitClass $class): string
    {
        return '/api/v1/failureSamples/'.$class->value;
    }

    /**
     * The path of the sample of a class that counts the answers it marks.
     *
     * @param  RateLimitClass  $class  The class.
     */
    public static function markedPath(RateLimitClass $class): string
    {
        return '/api/v1/failureSamples/marked/'.$class->value;
    }
}
