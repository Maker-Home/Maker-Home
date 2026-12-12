<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\SetResponseStatus;
use App\Support\Api\OperationDeclarations;
use App\Support\Contract\ContractFrame;
use App\Support\Contract\PathParameterSchemas;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Routes;
use Tests\Unit\Contract\Samples\People\ListSketches;
use Tests\Unit\Contract\Samples\People\MakeSketch;
use Tests\Unit\Contract\Samples\People\ReadSketch;
use Tests\Unit\Contract\Samples\People\ReadSketchType;
use Tests\Unit\Contract\Samples\People\ReceiveSketchNotice;
use Tests\Unit\Contract\Samples\People\RemoveSketch;

/**
 * The contract's sample operations, registered as a part registers its own: routes as a route file declares
 * them, and the one path parameter that is not an id. Their controllers are filed under the tag `people` of
 * the members area, so each declares its permission by the rule: listing asks `members.sketch.view`, built in
 * for the caller's own records, making `members.person.create`, reading `members.person.view`, and removing
 * `members.sketch.delete`, a key the catalogue does not have.
 */
final class SampleSketches
{
    /** The samples' tag. */
    public const string TAG = 'sketches';

    /**
     * Register the operations on an application.
     *
     * @param  Application  $app  The test's application.
     * @return list<Route> The operations' routes.
     */
    public static function register(Application $app): array
    {
        $app->make(PathParameterSchemas::class)->declare('sketchType', 'How far the sketches are.', enum: SketchType::class);
        $routes = [];
        Routes::prefix('api/v1')->middleware(OperationDeclarations::GROUP)->group(static function () use (&$routes): void {
            $routes[] = Routes::get('/sketches', ListSketches::class)->middleware([
                CheckPermission::byPath(alsoFor: [Relationship::Own], ownRecords: true),
                RateLimit::using(RateLimitClass::Admin),
                CheckReauthentication::using(Reauthentication::None),
                CheckScope::using(TokenScope::Everything),
            ]);
            $routes[] = Routes::post('/sketches', MakeSketch::class)->middleware([
                CheckPermission::byPath(resource: 'person'),
                RateLimit::using(RateLimitClass::Admin),
                CheckReauthentication::using(Reauthentication::Recent),
                CheckScope::using(TokenScope::Everything),
                KeepIdempotency::class,
                DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::TakenByAnother, RefusalCode::RoleHolder),
                SetResponseStatus::using(201),
            ]);
            $routes[] = Routes::get('/sketches/{sketchId}', ReadSketch::class)->middleware([
                CheckPermission::byPath(resource: 'person'),
                RateLimit::using(RateLimitClass::SignedInMember),
                CheckReauthentication::using(Reauthentication::None),
                CheckScope::using(TokenScope::Everything, TokenScope::PayLink),
            ]);
            $routes[] = Routes::delete('/sketches/{sketchId}', RemoveSketch::class)->middleware([
                CheckPermission::byPath(),
                RateLimit::using(RateLimitClass::Admin),
                CheckReauthentication::using(Reauthentication::None),
                CheckScope::using(TokenScope::Everything),
                DeclareRefusals::using(RefusalCode::TakenByAnother),
            ]);
            $routes[] = Routes::post('/sketchNotices', ReceiveSketchNotice::class)->middleware([
                CheckPermission::public(),
                RateLimit::using(RateLimitClass::IncomingNotification),
                CheckReauthentication::using(Reauthentication::None),
                CheckScope::none(),
                DeclareRefusals::using(RefusalCode::NoCredential),
            ]);
            $routes[] = Routes::get('/sketchTypes/{sketchType}', ReadSketchType::class)->middleware([
                CheckPermission::public(),
                RateLimit::using(RateLimitClass::PublicReading),
                CheckReauthentication::using(Reauthentication::None),
                CheckScope::none(),
            ]);
        });

        return $routes;
    }

    /**
     * The contract frame with the samples' tag beside the real ones.
     */
    public static function frame(): ContractFrame
    {
        return new ContractFrame([...ContractFrame::TAGS, self::TAG => ['area' => Area::Members, 'title' => 'Sample sketches', 'description' => 'Sample sketches.']]);
    }
}
