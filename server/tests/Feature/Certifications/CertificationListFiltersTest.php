<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationPermission;
use Database\Fixtures\Samples\CertificationSamples;
use Illuminate\Support\Facades\DB;

/**
 * The search and the filters of the list of certifications (docs/design.md ADM-1, CERT-1, CERT-15, PRM-5,
 * PRM-7): words found in the name; those that carry any permission, or none. The filter on an ID check is gone
 * and is answered as any filter the list does not know. Each keeps to the reach the list gives the caller, so a steward is never given more
 * by a filter, and a page costs the same statements however many rows it holds.
 */
final class CertificationListFiltersTest extends CertificationsTestCase
{
    public function test_a_search_keeps_to_the_names_that_hold_every_word_case_ignored(): void
    {
        $admin = $this->keeper();
        $word = $this->ids->next()->value;
        $both = $this->certification($admin['headers'], ['name' => CertificationSamples::CERTIFICATIONS['tableSaw'][0]." {$word}"]);
        $this->certification($admin['headers'], ['name' => "Band saw {$word}", 'description' => 'A table to cut on.']);
        $this->certification($admin['headers'], ['name' => 'Table router '.$this->ids->next()->value]);

        $this->assertSame([$both], $this->listed($admin['headers'], ['search' => "TABLE {$word}"]));
        $this->assertCount(2, $this->listed($admin['headers'], ['search' => "saw {$word}"]));
        $this->callOperation('GET', '/api/v1/certifications?search=a', headers: $admin['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['search']]]);
    }

    public function test_carries_permissions_keeps_to_those_that_carry_any_or_none(): void
    {
        $admin = $this->keeper();
        $word = $this->ids->next()->value;
        $carriesOne = $this->certification($admin['headers'], ['name' => "One {$word}"]);
        $carriesTwo = $this->certification($admin['headers'], ['name' => "Two {$word}"]);
        $none = $this->certification($admin['headers'], ['name' => "None {$word}"]);
        DB::transaction(function () use ($carriesOne, $carriesTwo): void {
            (new CertificationPermission(['certification_id' => $this->keyOf($carriesOne), 'permission' => Permission::EventsSessionView->value]))->save();
            (new CertificationPermission(['certification_id' => $this->keyOf($carriesTwo), 'permission' => Permission::MembersPersonView->value]))->save();
            (new CertificationPermission(['certification_id' => $this->keyOf($carriesTwo), 'permission' => Permission::EventsSessionView->value]))->save();
        });

        $this->assertEqualsCanonicalizing([$carriesOne, $carriesTwo], $this->listed($admin['headers'], ['search' => $word, 'carriesPermissions' => 'true']));
        $this->assertSame([$none], $this->listed($admin['headers'], ['search' => $word, 'carriesPermissions' => 'false']));
    }

    public function test_the_filter_on_an_id_check_is_answered_as_a_filter_the_list_does_not_know(): void
    {
        $admin = $this->keeper();

        $gone = $this->callOperation('GET', '/api/v1/certifications?requiresIdentityCheck=true', headers: $admin['headers']);
        $unknown = $this->callOperation('GET', '/api/v1/certifications?notAFilter=true', headers: $admin['headers']);

        $this->assertSame([$unknown->getStatusCode(), $unknown->json('error.code')], [$gone->getStatusCode(), $gone->json('error.code')]);
    }

    public function test_the_filters_narrow_a_stewards_reach_and_never_widen_it(): void
    {
        $admin = $this->keeper();
        $shop = $this->area($admin['headers']);
        $elsewhere = $this->area($admin['headers']);
        $word = $this->ids->next()->value;
        $ours = $this->certification($admin['headers'], ['name' => "Ours {$word}", 'areaId' => $shop]);
        $oursPlain = $this->certification($admin['headers'], ['name' => "Ours plain {$word}", 'areaId' => $shop]);
        $this->certification($admin['headers'], ['name' => "Theirs {$word}", 'areaId' => $elsewhere]);
        $this->certification($admin['headers'], ['name' => "Nobodys {$word}"]);
        $steward = $this->limited(HoldingLimitType::Area, $shop);

        $this->assertEqualsCanonicalizing([$ours, $oursPlain], $this->listed($steward['headers'], ['search' => $word]));
        $this->assertEqualsCanonicalizing([$ours, $oursPlain], $this->listed($steward['headers'], ['search' => $word, 'carriesPermissions' => 'false']));
        $this->assertCount(4, $this->listed($admin['headers'], ['search' => $word, 'carriesPermissions' => 'false']));
    }

    public function test_a_page_costs_the_same_statements_however_many_rows_it_holds(): void
    {
        $admin = $this->keeper();
        $few = $this->ids->next()->value;
        $many = $this->ids->next()->value;
        foreach ([$few => 2, $many => 6] as $word => $count) {
            foreach (range(1, $count) as $n) {
                $this->certification($admin['headers'], ['name' => "Rows {$word} {$n}", 'areaId' => $this->area($admin['headers']), 'programId' => $this->program()]);
            }
        }
        $query = ['carriesPermissions' => 'false', 'requiredToEnter' => 'false'];
        $this->listed($admin['headers'], ['search' => $few, ...$query]);

        [$forFew, $fewRows] = $this->statements(fn (): array => $this->listed($admin['headers'], ['search' => $few, ...$query]));
        [$forMany, $manyRows] = $this->statements(fn (): array => $this->listed($admin['headers'], ['search' => $many, ...$query]));

        $this->assertCount(2, $fewRows);
        $this->assertCount(6, $manyRows);
        $this->assertSame($forFew, $forMany);
    }

    /**
     * The ids the list gives a caller for a query.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  array<string, string>  $query  The search and the filters.
     * @return list<string>
     */
    private function listed(array $as, array $query): array
    {
        return $this->ids($this->callOperation('GET', '/api/v1/certifications?'.http_build_query(['limit' => 200, ...$query]), headers: $as)->assertStatus(200));
    }

    /**
     * A certification's row key.
     *
     * @param  string  $id  Its public id.
     */
    private function keyOf(string $id): int
    {
        return (int) $this->stored(Certification::class)->where('public_id', $id)->value('id');
    }

    /**
     * How many statements reach the database while something runs, and what it gave.
     *
     * @param  \Closure(): list<string>  $run  What runs.
     * @return array{0: int, 1: list<string>}
     */
    private function statements(\Closure $run): array
    {
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $given = $run();

        return [$count, $given];
    }
}
