<?php

declare(strict_types=1);

namespace Tests\Feature\AppData;

use App\Contracts\People\PersonMerger;
use App\Models\AppData\AppData;
use App\Models\People\Person;
use App\Services\SignIn\ClientService;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * Where what apps keep goes (docs/design.md API-27, MEM-14, AUD-9, R51): the table passes the audit
 * census, with no default and no reference that acts by itself. Removing an app removes every object it
 * kept, through the audit path, and leaves another app's alone. A merge keeps, for each app, the kept
 * person's object, and moves the merged person's only where the kept person has none.
 */
final class AppDataStoreTest extends AppDataTestCase
{
    public function test_the_record_declares_every_column_and_reference_and_its_table_acts_on_nothing(): void
    {
        $this->assertContains(AppData::class, AuditedModelCensus::applicationModels());
        $this->assertSame([], AuditedModelCensus::findings([AppData::class]));
        $this->assertContains('app_data', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['app_data']));
    }

    public function test_removing_an_app_removes_every_object_it_kept_and_no_other_apps(): void
    {
        [$first, $asFirst, $removed] = $this->throughApp();
        [$second] = $this->throughApp();
        [, , $kept] = $this->throughApp();
        $token = $this->callers->withPersonalToken($second)['headers'];
        $this->change($first, $removed, ['a' => 1], $this->callers->withPersonalToken($first)['headers'])->assertStatus(200);
        $this->change($second, $removed, ['a' => 2], $token)->assertStatus(200);
        $this->change($second, $kept, ['b' => 3], $token)->assertStatus(200);
        $rows = $this->stored(AppData::class)->where('client_id', $removed->public_id)->pluck('public_id')->all();

        $this->app->make(ClientService::class)->remove($removed);

        $this->assertSame(0, $this->stored(AppData::class)->where('client_id', $removed->public_id)->count());
        $this->assertSame([$kept->public_id], $this->clientsOf($second));
        foreach ($rows as $row) {
            $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $row)->where('action', 'deleted')->count(), 'Each is removed through the audit path.');
        }
        $this->read($first, $removed, $asFirst)->assertStatus(401);
        $this->read($second, $kept, $token)->assertStatus(200)->assertJsonPath('data.b', 3);
    }

    public function test_a_merge_keeps_the_kept_persons_object_of_each_app_and_moves_the_merged_persons_only_where_they_have_none(): void
    {
        [$kept] = $this->throughApp();
        [$merged] = $this->throughApp();
        [, , $both] = $this->throughApp();
        [, , $onlyMerged] = $this->throughApp();
        $keptToken = $this->callers->withPersonalToken($kept)['headers'];
        $mergedToken = $this->callers->withPersonalToken($merged)['headers'];
        $this->change($kept, $both, ['who' => 'kept'], $keptToken)->assertStatus(200);
        $this->change($merged, $both, ['who' => 'merged'], $mergedToken)->assertStatus(200);
        $this->change($merged, $onlyMerged, ['who' => 'merged'], $mergedToken)->assertStatus(200);

        $answer = $this->app->make(PersonMerger::class)->merge($kept, $merged, $kept);
        $this->assertInstanceOf(Person::class, $answer, $answer instanceof Refusal ? $answer->devMessage : '');

        $this->assertSame(0, $this->keptAbout($merged));
        $this->assertEqualsCanonicalizing([$both->public_id, $onlyMerged->public_id], $this->clientsOf($kept));
        $this->read($kept, $both, $keptToken)->assertStatus(200)->assertJsonPath('data.who', 'kept');
        $this->read($kept, $onlyMerged, $keptToken)->assertStatus(200)->assertJsonPath('data.who', 'merged');
        $this->assertSame('notFound', $this->refusalCode($this->appData->change($merged, $both, (object) ['late' => true])), 'A change for a person merged away keeps nothing.');
        $this->assertSame(0, $this->keptAbout($merged));
    }

    /**
     * The apps that keep an object about a person.
     *
     * @param  Person  $person  The person.
     * @return list<string> The apps' ids.
     */
    private function clientsOf(Person $person): array
    {
        return array_values(array_map(strval(...), $this->stored(AppData::class)->where('person_id', $person->id)->pluck('client_id')->all()));
    }

    /**
     * The code of a refusal, or what was answered in its place.
     *
     * @param  object  $answer  The answer.
     */
    private function refusalCode(object $answer): string
    {
        return $answer instanceof Refusal ? $answer->code->value : get_debug_type($answer);
    }
}
