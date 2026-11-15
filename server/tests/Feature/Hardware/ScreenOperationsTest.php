<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\MemoryLogger;
use Tests\Support\TableText;

/**
 * The operation setHardwareScreen (docs/design.md R519, INT-14, AUD-1, D38): what a reader is told to
 * show while it waits is set whole, in the order given, by an admin who may manage hardware; every shape it
 * refuses is a 400 naming the field and changes nothing; a change is one audit entry under the admin, the
 * same words twice write once, and an empty layout with no lines clears it; a retired reader and an
 * id that names no hardware are not found; the words are in no log line; the reader's own read, the
 * admins' read and the list answer the same.
 */
final class ScreenOperationsTest extends HardwareTestCase
{
    /** The words the bench's samples give a key. */
    private const array SAMPLE = ['heading' => 'Welcome', 'place' => 'Sample place', 'link' => 'https://example.org', 'note' => 'Scan your code here'];

    public function test_the_words_are_kept_in_the_order_given_and_answered_by_the_key_and_the_list(): void
    {
        $admin = $this->manager();
        $made = $this->reader($admin['headers']);
        $reordered = ['note' => 'Scan your code here', 'link' => 'https://example.org', 'heading' => 'Welcome', 'place' => 'Sample place'];

        $set = $this->setScreen($made['id'], 'welcome', $reordered, $admin['headers']);

        $set->assertStatus(200)->assertJsonPath('id', $made['id'])->assertJsonPath('screen.layout', 'welcome');
        $this->assertSame(['note', 'link', 'heading', 'place'], array_keys((array) $set->json('screen.values')), 'The order given is the order answered.');
        $this->assertStringContainsString('"screen":{"layout":"welcome","values":{"note":"Scan your code here","link":"https://example.org","heading":"Welcome","place":"Sample place"}}', (string) $set->getContent());
        $read = $this->callOperation('GET', '/api/v1/hardware/'.$made['id'], headers: $admin['headers'])->assertStatus(200);
        $this->assertSame($set->json('screen'), $read->json('screen'));
        $listed = $this->callOperation('GET', '/api/v1/hardware?limit=200', headers: $admin['headers'])->assertStatus(200);
        $item = array_values(array_filter((array) $listed->json('items'), static fn (array $key): bool => $key['id'] === $made['id']));
        $this->assertSame($set->json('screen'), $item[0]['screen'] ?? null);
    }

    public function test_a_key_with_nothing_set_answers_an_empty_layout_and_an_empty_object(): void
    {
        $admin = $this->manager();
        $made = $this->reader($admin['headers']);

        $read = $this->callOperation('GET', '/api/v1/hardware/'.$made['id'], headers: $admin['headers'])->assertStatus(200);

        $this->assertStringContainsString('"screen":{"layout":"","values":{}}', (string) $read->getContent());
    }

    public function test_a_change_is_one_audit_entry_under_the_admin_with_the_words_before_and_after_and_the_same_words_write_once(): void
    {
        $admin = $this->manager();
        $made = $this->reader($admin['headers']);
        $this->setScreen($made['id'], 'welcome', ['heading' => 'Welcome'], $admin['headers'])->assertStatus(200);
        $this->assertSame(1, $this->changesAfterSetUp($made['id']));

        $this->setScreen($made['id'], 'welcome', ['heading' => 'Welcome'], $admin['headers'])->assertStatus(200);
        $this->assertSame(1, $this->changesAfterSetUp($made['id']), 'The same words set twice write once.');

        $this->setScreen($made['id'], 'welcome', ['heading' => 'Hello'], $admin['headers'])->assertStatus(200);
        $this->assertSame(2, $this->changesAfterSetUp($made['id']));
        $entry = DB::table('audit_entries')->where('record_kind', 'hardware')->where('record_public_id', $made['id'])->where('action', 'updated')->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame($admin['personId'], $entry->actor_person_id);
        $changes = [];
        foreach ((array) json_decode((string) $entry->changes, true) as $change) {
            if (is_array($change)) {
                $changes[(string) $change['field']] = $change;
            }
        }
        $this->assertSame([['heading', 'Welcome']], json_decode((string) ($changes['screenValues']['before'] ?? ''), true), 'The words before.');
        $this->assertSame([['heading', 'Hello']], json_decode((string) ($changes['screenValues']['after'] ?? ''), true), 'The words after.');
        $this->assertArrayNotHasKey('screenLayout', $changes, 'Only what changed is in the entry.');
    }

    public function test_an_empty_layout_with_no_lines_clears_it(): void
    {
        $admin = $this->manager();
        $made = $this->reader($admin['headers']);
        $this->setScreen($made['id'], 'welcome', self::SAMPLE, $admin['headers'])->assertStatus(200);

        $cleared = $this->setScreen($made['id'], '', [], $admin['headers']);

        $cleared->assertStatus(200)->assertJsonPath('screen.layout', '');
        $this->assertStringContainsString('"screen":{"layout":"","values":{}}', (string) $cleared->getContent());
        $row = DB::table('hardware')->where('public_id', $made['id'])->first(['screen_layout', 'screen_values']);
        $this->assertNull($row?->screen_layout);
        $this->assertNull($row?->screen_values);
        $this->setScreen($made['id'], 'plain', [], $admin['headers'])->assertStatus(200)->assertJsonPath('screen.layout', 'plain');
    }

    public function test_each_shape_it_refuses_is_a_400_that_names_the_field_and_changes_nothing(): void
    {
        $admin = $this->manager();
        $made = $this->reader($admin['headers']);
        $this->setScreen($made['id'], 'welcome', ['heading' => 'Welcome'], $admin['headers'])->assertStatus(200);
        $nine = [];
        foreach (range(1, 9) as $n) {
            $nine['line'.$n] = 'Line '.$n;
        }
        $cases = [
            'a value of 101 characters' => ['welcome', ['heading' => str_repeat('a', 101)], 'values.heading'],
            'a ninth value' => ['welcome', $nine, 'values'],
            'a value with <' => ['welcome', ['heading' => 'Hello <b>'], 'values.heading'],
            'a value with >' => ['welcome', ['heading' => 'a > b'], 'values.heading'],
            'a line break' => ['welcome', ['heading' => "Two\nlines"], 'values.heading'],
            'a tab' => ['welcome', ['heading' => "A\ttab"], 'values.heading'],
            'a control character past the first block' => ['welcome', ['heading' => "Next\u{0085}line"], 'values.heading'],
            'the start of a key' => ['welcome', ['heading' => 'mhk_abcdefghijkl_rest'], 'values.heading'],
            'the start of a printed code, in capitals and after a space' => ['welcome', ['heading' => ' MHC_abc'], 'values.heading'],
            'an empty value' => ['welcome', ['heading' => ''], 'values.heading'],
            'a value of spaces' => ['welcome', ['heading' => '   '], 'values.heading'],
            'a value that is a list' => ['welcome', ['heading' => ['Welcome']], 'values.heading'],
            'a name that begins with a digit' => ['welcome', ['1heading' => 'Welcome'], 'values.1heading'],
            'a name with a mark' => ['welcome', ['head-ing' => 'Welcome'], 'values.head-ing'],
            'a name of 33 characters' => ['welcome', ['h'.str_repeat('a', 32) => 'Welcome'], 'values.h'.str_repeat('a', 32)],
            'a layout that begins with a digit' => ['1welcome', [], 'layout'],
            'a layout with a space' => ['wel come', [], 'layout'],
            'a layout of spaces' => ['   ', [], 'layout'],
            'a layout of 33 characters' => ['w'.str_repeat('a', 32), [], 'layout'],
            'values with no layout' => ['', ['heading' => 'Welcome'], 'values'],
        ];
        foreach ($cases as $case => [$layout, $values, $field]) {
            $refused = $this->setScreen($made['id'], $layout, $values, $admin['headers']);

            $refused->assertStatus(400)->assertJsonPath('error.code', 'malformed');
            $this->assertArrayHasKey($field, (array) $refused->json('error.fields'), $case);
        }
        foreach ([['values' => new \stdClass], ['layout' => 'welcome'], ['layout' => null, 'values' => new \stdClass], ['layout' => 'welcome', 'values' => 'Welcome'], ['layout' => 'welcome', 'values' => new \stdClass, 'inService' => true]] as $body) {
            $this->callOperation('PUT', '/api/v1/hardware/'.$made['id'].'/screen', $body, $admin['headers'])->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        }

        $this->assertSame(1, $this->changesAfterSetUp($made['id']), 'Nothing refused changed the key.');
        $this->callOperation('GET', '/api/v1/hardware/'.$made['id'], headers: $admin['headers'])->assertJsonPath('screen.values', ['heading' => 'Welcome']);
    }

    public function test_one_of_the_largest_screens_it_takes_is_kept(): void
    {
        $admin = $this->manager();
        $made = $this->reader($admin['headers']);
        $eight = [];
        foreach (range(1, 8) as $n) {
            $eight['l'.str_repeat('x', 30).$n] = str_repeat('é', 100);
        }

        $this->setScreen($made['id'], 'w'.str_repeat('a', 31), $eight, $admin['headers'])->assertStatus(200)->assertJsonPath('screen.values', $eight);
    }

    public function test_who_may_not_manage_hardware_is_refused_and_so_is_its_own_key(): void
    {
        $maker = $this->manager();
        $made = $this->reader($maker['headers']);
        $viewer = $this->admin([Area::Access->value => Level::View]);
        $member = $this->callers->signedIn();
        $personal = $this->callers->withPersonalToken();
        $path = '/api/v1/hardware/'.$made['id'].'/screen';
        $body = ['layout' => 'welcome', 'values' => ['heading' => 'Welcome']];

        $this->callOperation('PUT', $path, $body)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('PUT', $path, $body, $viewer['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'access.hardware.manage');
        $this->callOperation('PUT', $path, $body, $member['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('PUT', $path, $body, $personal['headers'])->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('PUT', $path, $body, $this->withKey($made['key']))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame(0, $this->changesAfterSetUp($made['id']));
    }

    public function test_a_retired_reader_and_an_id_that_names_no_hardware_are_not_found(): void
    {
        $admin = $this->manager();
        $made = $this->reader($admin['headers']);
        $person = $this->app->make(PersonFixture::class)->person();
        $this->callOperation('DELETE', '/api/v1/hardware/'.$made['id'], headers: $admin['headers'])->assertStatus(200);
        $entries = $this->changesAfterSetUp($made['id']);

        $revoked = $this->setScreen($made['id'], 'welcome', ['heading' => 'Welcome'], $admin['headers']);
        $unknown = $this->setScreen($this->ids->next()->value, 'welcome', ['heading' => 'Welcome'], $admin['headers']);
        $someone = $this->setScreen($person->public_id, 'welcome', ['heading' => 'Welcome'], $admin['headers']);

        $revoked->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $unknown->assertStatus(404);
        $someone->assertStatus(404);
        $this->assertSame($unknown->json('error'), $someone->json('error'), 'Another person\'s id is answered as one that does not exist.');
        $this->assertSame($entries, $this->changesAfterSetUp($made['id']));
    }

    public function test_the_words_are_in_no_log_line(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $admin = $this->manager();
        $made = $this->reader($admin['headers']);
        $marker = 'Marker'.bin2hex(random_bytes(6));

        $this->setScreen($made['id'], 'welcome', ['heading' => $marker], $admin['headers'])->assertStatus(200);
        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $this->withKey($made['key']))->assertStatus(200)->assertJsonPath('hardware.screen.values.heading', $marker);

        $this->assertStringNotContainsString($marker, (string) json_encode($log->entries()));
        $this->assertTrue(TableText::anyHolds(['hardware'], $marker), 'The words are kept on the key.');
        $this->assertSame([], array_filter($this->hooks->announced, static fn (array $hook): bool => str_contains((string) json_encode($hook[1]), $marker)), 'No hook carries them.');
    }

    /**
     * Set what a key shows, through the operation.
     *
     * @param  string  $id  The key's id.
     * @param  string  $layout  The layout.
     * @param  array<string, mixed>  $values  The values; empty is sent as an empty object.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function setScreen(string $id, string $layout, array $values, array $as): TestResponse
    {
        return $this->callOperation('PUT', '/api/v1/hardware/'.$id.'/screen', ['layout' => $layout, 'values' => $values === [] ? new \stdClass : $values], $as);
    }

    /**
     * How many changes the trail holds of a reader since it was set up: the hand-in of its code is the
     * one entry before them.
     *
     * @param  string  $id  The reader's id.
     */
    private function changesAfterSetUp(string $id): int
    {
        return $this->hardwareEntries($id, 'updated') - 1;
    }
}
