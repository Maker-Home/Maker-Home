<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Enums\Catalogue\Permission;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Services\Certifications\CertificationHoldings;
use App\Support\ActedBy;
use App\Support\PeopleSets\PeopleSetChoice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a holding presents of its certification's documents (docs/design.md CNT-7, CERT-6): the documents the
 * certification carries that the caller may read, the holder's to keep while the holding is current, due for
 * renewal, or expired and still renewable, and none once it has lapsed or been revoked; given to the holder and to
 * whoever reads the holding, each of them what they may read. A holding names the area its certification belongs to,
 * or none for the organization's as a whole (CERT-1). A page of holdings costs the same statements
 * however many holdings and documents it holds.
 *
 * Its test of the statements takes seconds, so it is in the group slow, which the default run leaves out and a
 * landing runs: `mh test phpunit integration --group slow`.
 */
final class PresentedHoldingDocumentsTest extends AttachedDocumentsTestCase
{
    /** Whether each holding presents its documents, by how it stands, with the days ago it was granted. */
    private const array PRESENTS = [
        'current' => [0, true],
        'dueForRenewal' => [self::VALIDITY_DAYS - self::RENEWAL_OPENS_DAYS + 2, true],
        'expired' => [self::VALIDITY_DAYS + 3, true],
        'lapsed' => [self::VALIDITY_DAYS + self::RENEWABLE_DAYS, false],
        'revoked' => [0, false],
    ];

    public function test_a_holding_presents_its_certification_s_documents_while_it_can_still_be_the_holder_s(): void
    {
        $certification = $this->certificationIn(null);
        $forHolders = $this->procedure(self::holdersOf($certification));
        $forEveryone = $this->procedure();
        $forBoard = $this->procedure(new PeopleSetChoice(PeopleSetKey::RoleHolders, $this->role()->public_id));
        $this->carriedBy($certification, [$forHolders, $forBoard, $forEveryone]);
        $now = CarbonImmutable::now();
        [, $viewer] = $this->signedIn([Permission::CertificationsCertificationHoldingView, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);

        foreach (self::PRESENTS as $state => [$daysAgo, $presents]) {
            $person = $this->withFactor();
            $this->travelTo($now->subDays($daysAgo));
            $this->grantNow($person, $certification);
            $this->travelTo($now);
            if ($state === 'revoked') {
                $holding = $this->stored(CertificationHolding::class)->where('person_id', $person->id)->sole();
                DB::transaction(fn (): CertificationHolding => $this->app->make(CertificationHoldings::class)->revoke($holding, ActedBy::system(), 'Unsafe at the machine.'));
            }
            $asHolder = $this->callers->signedIn($person)['headers'];
            $expected = $presents ? [$forHolders->public_id, $forEveryone->public_id] : [];

            $own = $this->holdingsOf($person, $asHolder)->assertStatus(200);
            $this->assertSame($expected, array_column((array) $own->json('items.0.documents'), 'id'), "{$state}, to the holder");
            $read = $this->callOperation('GET', '/api/v1/certificationHoldings/'.$own->json('items.0.id'), headers: $asHolder)->assertStatus(200);
            $this->assertSame($expected, array_column((array) $read->json('documents'), 'id'), "{$state}, read by the holder");
            // A reader of the holding is given what they may read: the document for everyone alone.
            $byViewer = $this->callOperation('GET', '/api/v1/certificationHoldings/'.$own->json('items.0.id'), headers: $viewer)->assertStatus(200);
            $this->assertSame($presents ? [$forEveryone->public_id] : [], array_column((array) $byViewer->json('documents'), 'id'), "{$state}, read by another");
        }
    }

    public function test_a_holding_names_the_area_its_certification_belongs_to_and_none_for_the_organization_s(): void
    {
        $shop = $this->newArea();
        $person = $this->withFactor();
        $this->grantNow($person, $inShop = $this->certificationIn($shop));
        $this->grantNow($person, $whole = $this->certificationIn(null));

        $areas = [];
        foreach ((array) $this->holdingsOf($person, $this->callers->signedIn($person)['headers'])->assertStatus(200)->json('items') as $item) {
            $this->assertIsArray($item);
            $areas[(string) $item['certification']['id']] = $item['area'] === null ? null : self::withoutTags($item['area']);
        }
        $this->assertSame([$inShop->public_id => ['id' => $shop->public_id, 'name' => $shop->name], $whole->public_id => null], [$inShop->public_id => $areas[$inShop->public_id], $whole->public_id => $areas[$whole->public_id]]);
    }

    #[Group('slow')]
    public function test_a_page_of_holdings_costs_the_same_for_three_as_for_thirty(): void
    {
        $person = $this->withFactor();
        $headers = $this->callers->signedIn($person)['headers'];
        $hold = function (int $count) use ($person): void {
            for ($made = 0; $made < $count; $made++) {
                $certification = $this->certificationIn(null);
                $this->carriedBy($certification, [$this->procedure(), $this->procedure(new PeopleSetChoice(PeopleSetKey::GoodStanding))]);
                $this->grantNow($person, $certification);
            }
        };
        $hold(3);
        $this->holdingsOf($person, $headers)->assertStatus(200);
        $three = $this->statementsOf(fn (): TestResponse => $this->holdingsOf($person, $headers)->assertStatus(200)->assertJsonCount(3, 'items'));
        $hold(27);
        $thirty = $this->statementsOf(fn (): TestResponse => $this->holdingsOf($person, $headers)->assertStatus(200)->assertJsonCount(30, 'items'));

        $this->assertSame($three, $thirty);
    }

    /**
     * A person's holdings, read by a caller, a page of up to fifty.
     *
     * @param  Person  $person  The holder.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return TestResponse<Response>
     */
    private function holdingsOf(Person $person, array $headers): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/certificationHoldings?limit=50', headers: $headers);
    }

    /**
     * How many statements some work makes.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function statementsOf(\Closure $work): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
