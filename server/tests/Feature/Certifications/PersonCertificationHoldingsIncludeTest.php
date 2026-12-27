<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Enums\Catalogue\Permission;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Support\Certifications\CertificationDetails;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;

/**
 * A person's certifications as the include `certificationHoldings` of their read (API-25, CERT-6, MEM-22).
 *
 * The tests marked slow are out of the default run: `mh test phpunit integration --group slow`.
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
        $this->grantPermissions($signedIn['person'], [Permission::MembersPersonView]);

        $read = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'?include=certificationHoldings', headers: $signedIn['headers'])->assertStatus(200);

        $this->assertNull($read->json('included.certificationHoldings'));
        $this->assertNotContains('certificationHoldings', (array) $read->json('includable'));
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
            $certification = DB::transaction(static fn (): Certification => $certifications->create(new CertificationDetails('Certification '.$made.' '.$person->public_id, '', null, null, 0, 0, [], null, null)));
            $this->assertTrue($holdings->grantFromImport($person, $certification, $this->day()));
        }
    }
}
