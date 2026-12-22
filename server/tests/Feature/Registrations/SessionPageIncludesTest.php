<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\Permission;
use App\Models\Sessions\Session;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Api\ScriptedReauthentications;

/**
 * The parts of a session's admin page that come with the session's read (docs/design.md API-25, R577, EVT-6, EVT-31,
 * HW-11, EVT-37): the first page of its open purchases, of its waitlist and of its access record, and every check-in
 * tablet. Each is given under its own list's permission, as that list answers it, and is left out of everything for
 * a caller without it; the access record waits for a recent reauthentication, as its list asks one.
 */
final class SessionPageIncludesTest extends AttendanceTestCase
{
    public function test_the_purchases_are_their_lists_first_page_and_left_out_without_its_permission(): void
    {
        $this->assertGivenAsAndLeftOut('purchases', 'purchases?limit=50&returnTotalSize=true', Permission::EventsSessionPurchaseView);
    }

    public function test_the_waitlist_is_its_lists_first_page_and_left_out_without_its_permission(): void
    {
        $this->assertGivenAsAndLeftOut('waitlistEntries', 'waitlistEntries?limit=100&returnTotalSize=true', Permission::EventsSessionWaitlistEntryView);
    }

    public function test_the_check_in_tablets_are_their_list_and_left_out_without_its_permission(): void
    {
        $this->assertGivenAsAndLeftOut('checkInTablets', 'checkInTablets', Permission::EventsCheckInTabletView);
    }

    public function test_the_access_record_waits_for_a_recent_reauthentication_then_is_its_lists_first_page(): void
    {
        $session = $this->aClass();
        $this->registered($session);
        [, $as] = $this->signedIn([Permission::EventsSessionView, Permission::EventsRegistrationView]);
        $reauthentications = new ScriptedReauthentications;
        $this->swap(ReauthenticationVerifier::class, $reauthentications);

        $waiting = $this->read($session, $as, 'accessRecords')->assertStatus(200);
        $reauthentications->given = true;
        $given = $this->read($session, $as, 'accessRecords')->assertStatus(200);
        $list = $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/accessRecords?limit=25&returnTotalSize=true', headers: $as)->assertStatus(200);

        $this->assertSame([['accessRecords'], []], [$waiting->json('includeWaiting'), (array) $waiting->json('included')], 'It waits, as its list asks a recent reauthentication.');
        $this->assertSame([$list->json('items'), $list->json('nextCursor'), $list->json('totalSize')], [$given->json('included.accessRecords.items'), $given->json('included.accessRecords.nextCursor'), $given->json('included.accessRecords.totalSize')]);
    }

    /**
     * Read a session with one include as a role that holds its permission and as one that reads the session alone,
     * and hold the first to what the include's own list answers and the second to nothing of it.
     *
     * @param  string  $include  The include.
     * @param  string  $path  The path of its list under the session's, with its query.
     * @param  Permission  $permission  Its permission.
     */
    private function assertGivenAsAndLeftOut(string $include, string $path, Permission $permission): void
    {
        $session = $this->aClass();
        $this->registered($session);
        [, $as] = $this->signedIn([Permission::EventsSessionView, $permission]);
        [, $without] = $this->signedIn([Permission::EventsSessionView]);

        $read = $this->read($session, $as, $include)->assertStatus(200);
        $list = $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/'.$path, headers: $as)->assertStatus(200);
        $refused = $this->read($session, $without, $include)->assertStatus(200);

        $this->assertSame([$include], $read->json('includable'));
        $this->assertSame([$list->json('items'), $list->json('nextCursor'), $list->json('totalSize')], [$read->json('included.'.$include.'.items'), $read->json('included.'.$include.'.nextCursor'), $read->json('included.'.$include.'.totalSize')], "The {$include} are their list's first page.");
        $this->assertSame('no-store', $read->headers->get('Cache-Control'));
        $this->assertSame([[], [], []], [$refused->json('includable'), (array) $refused->json('included'), $refused->json('includeWaiting')], "A role without {$permission->value} is offered none.");
    }

    /**
     * Read a session, with `include`.
     *
     * @param  Session  $session  The session.
     * @param  array<string, string>  $headers  Who calls.
     * @param  string  $include  What `include` sends.
     * @return TestResponse<Response>
     */
    private function read(Session $session, array $headers, string $include): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'?include='.$include, headers: $headers);
    }
}
