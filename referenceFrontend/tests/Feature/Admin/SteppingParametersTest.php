<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Events\EventList;
use App\Support\Admin\Lists\Stepping;
use Illuminate\Http\Request;
use Tests\Feature\Admin\Events\EventsScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * Stepping from a record whose page's path names more than the record (docs/design.md ADM-1): the route's
 * other parameters, given as they are, stand in every neighbor's link beside the neighbor's id, and a page
 * that gives none links as before.
 */
final class SteppingParametersTest extends EventsScreenTestCase
{
    public function test_each_neighbors_link_carries_the_routes_other_parameters_as_given(): void
    {
        $this->holding(PermissionKey::EventsEventView);
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT.'/neighbors', 200, [
            'etag' => '"rf3bc321ade091197facebffa883f5a44"',
            'previous' => ['id' => A::id('before'), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'Open night'],
            'next' => ['id' => A::id('after'), 'etag' => '"r55537de59c290faa783cfdfc26f2205c"', 'name' => 'Late night'],
            'place' => 3, 'totalSize' => 12, 'totalSizeIsMore' => false, 'inList' => true,
        ]);
        $request = Request::create('/admin/events/'.A::id('outer').'/listings/'.self::EVENT.'/posting', 'GET', ['from' => '/admin/events']);

        $steps = $this->app->make(Stepping::class)->steps($request, EventList::ROUTE, EventList::OPERATION, self::EVENT, 'admin.events.listings.mark', 'publisherId', ['eventId' => A::id('outer')]);

        $this->assertNotNull($steps);
        $this->assertSame('http://localhost/admin/events/'.A::id('outer').'/listings/'.A::id('before').'/posting?from=%2Fadmin%2Fevents', $steps->previous);
        $this->assertSame('http://localhost/admin/events/'.A::id('outer').'/listings/'.A::id('after').'/posting?from=%2Fadmin%2Fevents', $steps->next);
        $this->assertSame('3 of 12', $steps->place);
    }
}
