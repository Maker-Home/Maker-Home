<?php

declare(strict_types=1);

namespace Tests\Feature\Closures;

use App\Enums\Catalogue\Permission;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * readClosureNeighbors (ADM-1, EVT-27): a closure's place in the list of closures, the newest
 * first, as listing the closures gives it. The closures on either side are those beside it on the list's own
 * pages, a lifted one and an ended one among them, with its place and the list's total, each named by its
 * reason; every caller the list answers steps through it, a personal token and an integration key as a
 * person holding the permission does; every caller the list refuses is refused here in the same words and
 * counted the same; and the call is refused for an id that names no closure and for a field, since the list
 * takes no filter.
 */
final class ReadClosureNeighborsTest extends ClosuresTestCase
{
    public function test_the_closures_on_either_side_are_those_beside_it_on_the_lists_own_pages_lifted_and_ended_ones_among_them(): void
    {
        $as = $this->boardAdmin();
        $ended = $this->declared($as, 'Sample reason ended', 0, 1);
        $lifted = $this->declared($as, 'Sample reason lifted');
        $declared = $this->declared($as, 'Sample reason declared');
        $this->lift($lifted, $as)->assertStatus(200);
        $this->travelTo(CarbonImmutable::now()->addDays(2));
        [, $viewer] = $this->signedIn([Permission::EventsClosureView]);

        $walked = $this->assertStepsAsListed($viewer, [$ended, $lifted, $declared], 'a viewer');

        $this->assertSame([$declared, $lifted, $ended], array_slice($walked, 0, 3), 'The newest first.');
        $middle = $this->neighborsOf($lifted, $viewer)->assertStatus(200);
        $this->assertSame(['Sample reason declared', 'Sample reason ended'], [$middle->json('previous.name'), $middle->json('next.name')], 'A neighbor is named by its reason, as the list gives it.');
        $this->assertSame(['etag', 'previous', 'next', 'place', 'totalSize', 'totalSizeIsMore', 'inList'], array_keys((array) $middle->json()));
        $this->travelBack();
    }

    /**
     * Walk the list from its start, two to a page, until the page that passes the closures given, and hold
     * each of them to its place: the rows on either side, its place, the list's total, and an answer that is
     * not stored. The closures are the newest, so the list starts with them.
     *
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  list<string>  $closures  The closures' ids, the oldest first.
     * @param  string  $case  The case, for a failure.
     * @return list<string> The ids the walk passed, in order.
     */
    private function assertStepsAsListed(array $headers, array $closures, string $case): array
    {
        $walked = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/closures?limit=2'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $headers)->assertStatus(200);
            $passed = false;
            foreach ((array) $page->json('items') as $item) {
                $id = (string) ((array) $item)['id'];
                $walked[] = $id;
                $passed = $passed || ! in_array($id, $closures, true);
            }
            $next = $page->json('nextCursor');
            $cursor = is_string($next) && ! $passed ? $next : null;
        } while ($cursor !== null);
        $total = (int) $this->callOperation('GET', '/api/v1/closures?limit=1&returnTotalSize=true', headers: $headers)->assertStatus(200)->json('totalSize');
        foreach ($closures as $closure) {
            $place = array_search($closure, $walked, true);
            $this->assertIsInt($place, "{$case}: {$closure} is listed.");
            $placed = $this->neighborsOf($closure, $headers)->assertStatus(200);
            $this->assertSame($walked[$place - 1] ?? null, $placed->json('previous.id'), "{$case}: before {$closure}.");
            $this->assertSame($walked[$place + 1] ?? null, $placed->json('next.id'), "{$case}: after {$closure}.");
            $this->assertSame([$place + 1, $total, true, false], [$placed->json('place'), $placed->json('totalSize'), $placed->json('inList'), $placed->json('totalSizeIsMore')], "{$case}: the place of {$closure}.");
            $this->assertStringContainsString('no-store', (string) $placed->headers->get('Cache-Control'));
        }

        return $walked;
    }

    /**
     * A closure declared through the operation, with its reason.
     *
     * @param  array<string, string>  $as  The board admin's headers.
     * @param  string  $reason  Why.
     * @param  int  $fromDays  How many days from now it starts.
     * @param  int  $toDays  How many days from now it ends.
     * @return string Its id.
     */
    private function declared(array $as, string $reason, int $fromDays = 0, int $toDays = 20): string
    {
        return (string) $this->declareClosure(['reason' => $reason] + $this->closureBody([], $fromDays, $toDays), $as)->assertStatus(201)->json('id');
    }

    /**
     * A closure's place.
     *
     * @param  string  $closureId  The closure's id.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return TestResponse<Response>
     */
    private function neighborsOf(string $closureId, array $headers): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/closures/'.$closureId.'/neighbors', headers: $headers);
    }
}
