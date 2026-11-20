<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Services\Certifications\PersonCertificationHoldingsInclude;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationFacts;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use Database\Fixtures\CallerFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;

/**
 * A person's certifications as the include `certificationHoldings` of their read (docs/design.md API-25,
 * R577, CERT-6, MEM-22): the first page of listPersonCertificationHoldings at its default size, whose
 * cursor that list goes on from, given to a caller who holds the list's permission for the person and
 * left out and not offered to one who does not; read in a fixed number of statements.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class PersonCertificationHoldingsIncludeTest extends CertificationsTestCase
{
    #[Group('slow')]
    public function test_the_include_is_the_lists_first_page_and_its_cursor_goes_on_in_the_list(): void
    {
        $keeper = $this->keeper();
        $person = $this->people->person();
        $this->held($person, 51);

        $read = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'?include=certificationHoldings', headers: $keeper['headers'])->assertStatus(200);
        $list = $this->callOperation('GET', $this->holdingsOf($person), headers: $keeper['headers'])->assertStatus(200);

        $this->assertCount(50, (array) $read->json('included.certificationHoldings.items'));
        $this->assertSame($list->json('items'), $read->json('included.certificationHoldings.items'), 'The include is the list\'s own default page.');
        $this->assertContains('certificationHoldings', (array) $read->json('includable'));
        $next = $this->callOperation('GET', $this->holdingsOf($person).'?cursor='.$read->json('included.certificationHoldings.nextCursor'), headers: $keeper['headers'])->assertStatus(200);
        $this->assertCount(1, (array) $next->json('items'), 'Its cursor goes on in its list.');
        $this->assertNull($next->json('nextCursor'));
    }

    public function test_a_caller_without_the_lists_permission_is_not_given_it_or_offered_it(): void
    {
        $person = $this->people->person();
        $this->held($person, 1);
        $signedIn = $this->callers->admin();
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = $area === Area::Members ? Level::View : Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('People viewer '.$this->ids->next()->value, new AreaLevels($levels), []));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($signedIn['person'], $role, null, ActedBy::system()));

        $read = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'?include=certificationHoldings', headers: $signedIn['headers'])->assertStatus(200);

        $this->assertNull($read->json('included.certificationHoldings'));
        $this->assertNotContains('certificationHoldings', (array) $read->json('includable'));
    }

    public function test_it_runs_no_more_statements_than_it_states_whatever_the_number_of_holdings(): void
    {
        $keeper = $this->keeper();
        $person = $this->people->person();
        $include = $this->app->make(PersonCertificationHoldingsInclude::class);
        $caller = $this->app->make(CallerFixture::class)->caller($keeper['person']);
        $count = static function () use ($include, $person, $caller): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $include->give($person, $caller);
            $statements = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $statements;
        };
        $this->held($person, 2);
        $count();
        $few = $count();
        $this->held($person, 20);
        // A grant forgets what the caller held, as a change of a role does, so the first read after it is warm-up too.
        $count();
        $many = $count();

        $this->assertSame($few, $many, 'Two holdings and twenty cost the same.');
        $this->assertLessThanOrEqual($include->statements(), $many);
    }

    /**
     * Give a person holdings of new certifications, each as an import brings it, today.
     *
     * @param  Person  $person  The holder.
     * @param  int  $count  How many.
     */
    private function held(Person $person, int $count): void
    {
        $certifications = $this->app->make(Certifications::class);
        $holdings = $this->app->make(CertificationHoldings::class);
        for ($made = 0; $made < $count; $made++) {
            $certification = DB::transaction(static fn (): Certification => $certifications->create(new CertificationFacts('Certification '.$made.' '.$person->public_id, '', null, null, 0, 0, [], null, null, true)));
            $this->assertTrue($holdings->grantFromImport($person, $certification, $this->day()));
        }
    }
}
