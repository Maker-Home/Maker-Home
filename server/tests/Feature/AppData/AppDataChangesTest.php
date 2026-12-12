<?php

declare(strict_types=1);

namespace Tests\Feature\AppData;

use App\Http\Requests\AppData\ChangeAppDataRequest;
use App\Models\AppData\AppData;
use App\Models\People\Person;
use App\Models\SignIn\Client;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\MemoryLogger;

/**
 * Changing what an app keeps (docs/design.md API-27, API-26): a change is a JSON Merge Patch of the
 * object, so a property named is set, a null removes it, an object merges inside, and every property not
 * named stays; an object left empty is no row at all. The object once changed is at most
 * {@see ChangeAppDataRequest::MOST_BYTES} bytes of compact JSON, and a change past it is refused and
 * changes nothing. A data field that is missing, null or not an object is refused, and so is text with a
 * null character or a number too large to write, of which nothing is told; a patch with no properties
 * changes nothing. Every change is in the
 * trail with no value. A read and a change cost the same statements whatever is kept.
 */
final class AppDataChangesTest extends AppDataTestCase
{
    public function test_a_change_sets_removes_and_merges_inside_and_leaves_what_it_does_not_name(): void
    {
        [$person, $as, $client] = $this->throughApp();

        $this->change($person, $client, ['tours' => ['bar' => 1, 'card' => 2], 'practiceDone' => true, 'note' => 'kept'], $as)->assertStatus(200);
        $changed = $this->change($person, $client, ['tours' => ['card' => 3, 'bar' => null], 'practiceDone' => null], $as)->assertStatus(200);

        // A JSON object's properties have no order.
        $this->assertEquals(['tours' => ['card' => 3], 'note' => 'kept'], self::withoutTags($changed->json('data')));
        $this->assertEquals(['tours' => ['card' => 3], 'note' => 'kept'], self::withoutTags($this->read($person, $client, $as)->json('data')));
        $this->assertSame(1, $this->keptAbout($person));
    }

    public function test_an_object_left_empty_removes_the_row_and_reads_as_an_empty_object(): void
    {
        [$person, $as, $client] = $this->throughApp();
        $this->change($person, $client, ['a' => 1, 'b' => ['c' => true]], $as)->assertStatus(200);

        $emptied = $this->change($person, $client, ['a' => null, 'b' => null], $as)->assertStatus(200);

        $this->assertStringContainsString('"data":{}', (string) $emptied->getContent());
        $this->assertSame(0, $this->keptAbout($person));
        $this->assertStringContainsString('"data":{}', (string) $this->read($person, $client, $as)->assertStatus(200)->getContent());
        $this->change($person, $client, ['gone' => null], $as)->assertStatus(200);
        $this->assertSame(0, $this->keptAbout($person), 'Removing what is not there keeps nothing.');
    }

    public function test_an_object_keyed_by_numbers_and_an_empty_object_inside_are_kept_as_objects(): void
    {
        [$person, $as, $client] = $this->throughApp();

        $this->callOperationWithBody('PATCH', $this->path($person, $client), '{"data":{"versions":{"0":5},"seen":{},"list":[1,{"x":2}]}}', 'application/json', $as)->assertStatus(200);

        $data = json_decode((string) $this->read($person, $client, $as)->getContent(), false)->data;
        $this->assertEquals((object) ['versions' => (object) ['0' => 5], 'seen' => new \stdClass, 'list' => [1, (object) ['x' => 2]]], $data);
        $this->assertInstanceOf(\stdClass::class, $data->seen);
        $this->assertInstanceOf(\stdClass::class, $data->versions);
    }

    public function test_the_object_once_changed_may_be_exactly_its_limit_and_one_byte_more_is_refused_and_changes_nothing(): void
    {
        [$person, $as, $client] = $this->throughApp();
        // {"a":"…"} is eight bytes around the text.
        $this->change($person, $client, ['a' => str_repeat('x', ChangeAppDataRequest::MOST_BYTES - 8)], $as)->assertStatus(200);
        $this->assertSame(ChangeAppDataRequest::MOST_BYTES, strlen((string) json_encode($this->read($person, $client, $as)->json('data'))));

        $refused = $this->change($person, $client, ['b' => 1], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertSame(['data'], array_keys((array) $refused->json('error.fields')));
        $this->assertSame(['a'], array_keys((array) $this->read($person, $client, $as)->json('data')));

        $this->change($person, $client, ['a' => 'small', 'b' => 1], $as)->assertStatus(200)->assertJsonPath('data.b', 1);
    }

    public function test_a_data_field_that_is_missing_null_or_not_an_object_is_refused(): void
    {
        [$person, $as, $client] = $this->throughApp();

        foreach (['{}', '{"data":null}', '{"data":[1,2]}', '{"data":"text"}', '{"data":{"a":1},"other":1}'] as $body) {
            $this->callOperationWithBody('PATCH', $this->path($person, $client), $body, 'application/json', $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        }
        $this->assertSame(0, $this->keptAbout($person));
    }

    public function test_text_with_a_null_character_and_a_number_too_large_to_write_are_refused_and_told_nowhere(): void
    {
        [$person, $as, $client] = $this->throughApp();
        $log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $log);
        $marker = 'nul'.bin2hex(random_bytes(6));

        foreach (['{"data":{"note":"'.$marker.'\\u0000"}}', '{"data":{"'.$marker.'":1e400}}'] as $body) {
            $refused = $this->callOperationWithBody('PATCH', $this->path($person, $client), $body, 'application/json', $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
            $this->assertSame(['data'], array_keys((array) $refused->json('error.fields')));
            $this->assertStringNotContainsString($marker, (string) $refused->getContent());
        }
        $this->assertSame(0, $this->keptAbout($person));
        $this->assertStringNotContainsString($marker, json_encode($log->entries(), JSON_THROW_ON_ERROR));
    }

    public function test_a_patch_with_no_properties_answers_the_object_as_it_stands_and_writes_nothing(): void
    {
        [$person, $as, $client] = $this->throughApp();
        $this->change($person, $client, ['a' => 1], $as)->assertStatus(200);
        $row = $this->stored(AppData::class)->where('person_id', $person->id)->sole();
        $entries = DB::table('audit_entries')->where('record_public_id', $row->public_id)->count();

        $this->callOperationWithBody('PATCH', $this->path($person, $client), '{"data":{}}', 'application/json', $as)->assertStatus(200)->assertJsonPath('data.a', 1);

        $this->assertSame($entries, DB::table('audit_entries')->where('record_public_id', $row->public_id)->count());
        $this->assertSame($row->updated_at->format('Y-m-d H:i:s.u'), $this->stored(AppData::class)->whereKey($row->id)->sole()->updated_at->format('Y-m-d H:i:s.u'));
    }

    public function test_every_change_is_in_the_trail_with_no_value_and_a_change_that_changes_nothing_writes_nothing(): void
    {
        [$person, $as, $client] = $this->throughApp();
        $marker = 'trail'.bin2hex(random_bytes(6));

        $this->change($person, $client, ['note' => $marker], $as)->assertStatus(200);
        $row = $this->stored(AppData::class)->where('person_id', $person->id)->sole();
        $entries = DB::table('audit_entries')->where('record_public_id', $row->public_id)->count();
        $this->change($person, $client, ['note' => $marker], $as)->assertStatus(200);
        $this->assertSame($entries, DB::table('audit_entries')->where('record_public_id', $row->public_id)->count(), 'The same change again writes nothing.');
        $this->change($person, $client, ['note' => null], $as)->assertStatus(200);

        $this->assertSame(['created', 'deleted'], DB::table('audit_entries')->where('record_public_id', $row->public_id)->orderBy('sequence')->pluck('action')->all());
        $this->assertSame(0, DB::table('audit_entries')->where('record_public_id', $row->public_id)->where('changes', 'like', '%'.$marker.'%')->count(), 'No entry holds the value.');
    }

    public function test_a_read_and_a_change_cost_the_same_statements_whatever_is_kept(): void
    {
        [$person, $as, $client] = $this->throughApp();
        $this->change($person, $client, ['k' => 1], $as)->assertStatus(200);
        [$small, $smallChange] = $this->statementsOf($person, $client, $as);
        $many = [];
        for ($index = 0; $index < 200; $index++) {
            $many['key'.$index] = ['nested' => $index];
        }
        $this->change($person, $client, $many, $as)->assertStatus(200);

        $this->assertSame([$small, $smallChange], $this->statementsOf($person, $client, $as));
    }

    /**
     * How many statements a read, and a change of one property, ran.
     *
     * @param  Person  $person  The person.
     * @param  Client  $client  The app.
     * @param  array<string, string>  $as  The caller's headers.
     * @return array{0: int, 1: int}
     */
    private function statementsOf(Person $person, Client $client, array $as): array
    {
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $count = 0;
        $this->read($person, $client, $as)->assertStatus(200);
        $read = $count;
        $count = 0;
        $this->change($person, $client, ['k' => random_int(2, PHP_INT_MAX)], $as)->assertStatus(200);

        return [$read, $count];
    }
}
