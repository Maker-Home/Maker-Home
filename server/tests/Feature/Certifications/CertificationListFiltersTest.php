<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationPermissionApart;
use Illuminate\Support\Facades\DB;

/**
 * The search and the filters of the list of certifications (docs/design.md ADM-1, CERT-1, CERT-15, PRM-5,
 * PRM-7): words found in the name; those that carry any permission, or none; those that do, or do not,
 * require an ID check. Each keeps to the reach the list gives the caller, so a steward is never given more
 * by a filter, and a page costs the same statements however many rows it holds.
 */
final class CertificationListFiltersTest extends CertificationsTestCase
{
    public function test_a_search_keeps_to_the_names_that_hold_every_word_case_ignored(): void
    {
        $admin = $this->keeper();
        $word = $this->ids->next()->value;
        $both = $this->certification($admin['headers'], ['name' => "Table saw {$word}"]);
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
        $byLevel = $this->certification($admin['headers'], ['name' => "Level {$word}"]);
        $apart = $this->certification($admin['headers'], ['name' => "Apart {$word}"]);
        $none = $this->certification($admin['headers'], ['name' => "None {$word}"]);
        DB::transaction(function () use ($byLevel, $apart): void {
            $carrying = (new Certification)->newQuery()->where('public_id', $byLevel)->firstOrFail();
            $carrying->setAttribute('events_level', Level::View->value);
            $carrying->save();
            (new CertificationPermissionApart(['certification_id' => $this->keyOf($apart), 'permission' => Permission::MembersPersonList->value]))->save();
        });

        $this->assertEqualsCanonicalizing([$byLevel, $apart], $this->listed($admin['headers'], ['search' => $word, 'carriesPermissions' => 'true']));
        $this->assertSame([$none], $this->listed($admin['headers'], ['search' => $word, 'carriesPermissions' => 'false']));
    }

    public function test_requires_identity_check_keeps_to_those_that_do_or_do_not(): void
    {
        $admin = $this->keeper();
        $word = $this->ids->next()->value;
        $checked = $this->certification($admin['headers'], ['name' => "Checked {$word}", 'requiresIdCheck' => true]);
        $plain = $this->certification($admin['headers'], ['name' => "Plain {$word}"]);

        $this->assertSame([$checked], $this->listed($admin['headers'], ['search' => $word, 'requiresIdentityCheck' => 'true']));
        $this->assertSame([$plain], $this->listed($admin['headers'], ['search' => $word, 'requiresIdentityCheck' => 'false']));
    }

    public function test_the_filters_narrow_a_stewards_reach_and_never_widen_it(): void
    {
        $admin = $this->keeper();
        $shop = $this->area($admin['headers']);
        $elsewhere = $this->area($admin['headers']);
        $word = $this->ids->next()->value;
        $ours = $this->certification($admin['headers'], ['name' => "Ours {$word}", 'areaId' => $shop, 'requiresIdCheck' => true]);
        $oursPlain = $this->certification($admin['headers'], ['name' => "Ours plain {$word}", 'areaId' => $shop]);
        $this->certification($admin['headers'], ['name' => "Theirs {$word}", 'areaId' => $elsewhere, 'requiresIdCheck' => true]);
        $this->certification($admin['headers'], ['name' => "Nobodys {$word}", 'requiresIdCheck' => true]);
        $steward = $this->limited(HoldingLimitType::Area, $shop);

        $this->assertEqualsCanonicalizing([$ours, $oursPlain], $this->listed($steward['headers'], ['search' => $word]));
        $this->assertSame([$ours], $this->listed($steward['headers'], ['search' => $word, 'requiresIdentityCheck' => 'true']));
        $this->assertEqualsCanonicalizing([$ours, $oursPlain], $this->listed($steward['headers'], ['search' => $word, 'carriesPermissions' => 'false']));
        $this->assertCount(3, $this->listed($admin['headers'], ['search' => $word, 'requiresIdentityCheck' => 'true']));
    }

    public function test_a_page_costs_the_same_statements_however_many_rows_it_holds(): void
    {
        $admin = $this->keeper();
        $few = $this->ids->next()->value;
        $many = $this->ids->next()->value;
        foreach ([$few => 2, $many => 6] as $word => $count) {
            foreach (range(1, $count) as $n) {
                $this->certification($admin['headers'], ['name' => "Rows {$word} {$n}", 'areaId' => $this->area($admin['headers']), 'courseId' => $this->course()]);
            }
        }
        $query = ['carriesPermissions' => 'false', 'requiresIdentityCheck' => 'false', 'requiredToEnter' => 'false'];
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
