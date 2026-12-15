<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Sessions\ManagedSessionList;
use App\Support\Admin\Lists\Stepping;
use Illuminate\Http\Request;
use Tests\Feature\Admin\Sessions\SessionsScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * Stepping from a record whose page's path names more than the record (docs/design.md ADM-1): the route's
 * other parameters, given as they are, stand in every neighbor's link beside the neighbor's id, and a page
 * that gives none links as before.
 */
final class SteppingParametersTest extends SessionsScreenTestCase
{
    public function test_each_neighbors_link_carries_the_routes_other_parameters_as_given(): void
    {
        $this->holding(PermissionKey::EventsSessionView);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT.'/neighbors', 200, [
            'etag' => '"rf3bc321ade091197facebffa883f5a44"',
            'previous' => ['id' => A::id('before'), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'Open night'],
            'next' => ['id' => A::id('after'), 'etag' => '"r55537de59c290faa783cfdfc26f2205c"', 'name' => 'Late night'],
            'place' => 3, 'totalSize' => 12, 'totalSizeIsMore' => false, 'inList' => true,
        ]);
        $request = Request::create('/admin/sessions/'.A::id('outer').'/listings/'.self::EVENT.'/posting', 'GET', ['from' => '/admin/sessions']);

        $steps = $this->app->make(Stepping::class)->steps($request, ManagedSessionList::ROUTE, ManagedSessionList::OPERATION, self::EVENT, 'admin.sessions.listings.mark', 'publisherId', ['sessionId' => A::id('outer')]);

        $this->assertNotNull($steps);
        $this->assertSame('http://localhost/admin/sessions/'.A::id('outer').'/listings/'.A::id('before').'/posting?from=%2Fadmin%2Fsessions', $steps->previous);
        $this->assertSame('http://localhost/admin/sessions/'.A::id('outer').'/listings/'.A::id('after').'/posting?from=%2Fadmin%2Fsessions', $steps->next);
        $this->assertSame('3 of 12', $steps->place);
    }
}
