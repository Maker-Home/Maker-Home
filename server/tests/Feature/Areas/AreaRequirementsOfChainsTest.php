<?php

declare(strict_types=1);

namespace Tests\Feature\Areas;

use App\Enums\Requirements\RequirementType;
use App\Models\Areas\Area;
use App\Models\Documents\Document;
use App\Services\Areas\AreaRequirements;
use App\Support\Areas\AreaChain;
use App\Support\Areas\AreaRequirement;
use Illuminate\Support\Facades\DB;
use Tests\Support\Agreements\TestAgreements;

/**
 * What each of some places asks, read by its chain (docs/design.md ACC-30): the function the grant and the access
 * decision call. A chain with areas asks what each of its areas lists, the nearest first; an empty chain, a place
 * in no area, asks what every area at the top that is not retired lists, and nothing of a retired one or of an
 * area inside. Each agreement and the ID check is asked once, from the nearest area that lists it. However many
 * chains, and whether an empty one is among them, it is read in one statement. The clock stands still.
 */
final class AreaRequirementsOfChainsTest extends AreasTestCase
{
    /** The statements one call reads, for one chain, for several, and for an empty one. */
    private const int STATEMENTS_OF_AREA_REQUIREMENTS = 1;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_three_chains_and_an_empty_one_each_ask_what_their_areas_list_the_nearest_first_each_once_in_one_statement(): void
    {
        $admin = $this->manager();
        $agreements = $this->app->make(TestAgreements::class);
        [$placeAgreement, $shopRules, $roomRules, $otherSite, $retiredSite] = array_map(fn (int $each): Document => $agreements->create('Agreement '.$each.' '.$this->ids->next()->value, 'The text.'), range(1, 5));
        [$top, $shop, $bench] = $this->chain($admin['headers'], 3);
        $room = $this->area($admin['headers'], $top);
        $otherTop = $this->area($admin['headers']);
        $retiredTop = $this->area($admin['headers']);
        $this->set($admin['headers'], $top, [$this->agreed($placeAgreement), ['type' => 'identityCheck']]);
        $this->set($admin['headers'], $shop, [$this->agreed($shopRules), $this->agreed($placeAgreement)]);
        $this->set($admin['headers'], $room, [$this->agreed($roomRules)]);
        $this->set($admin['headers'], $otherTop, [$this->agreed($otherSite), ['type' => 'identityCheck']]);
        $this->set($admin['headers'], $retiredTop, [$this->agreed($retiredSite)]);
        $this->callOperationFromRead('DELETE', '/api/v1/areas/'.$retiredTop.'?moveTo='.$otherTop, headers: $admin['headers'])->assertStatus(200);
        $chains = [$this->chainOf($bench), $this->chainOf($shop), $this->chainOf($room), new AreaChain([])];
        $service = $this->app->make(AreaRequirements::class);

        $answers = [];
        $this->assertSame(self::STATEMENTS_OF_AREA_REQUIREMENTS, $this->statementsOf(function () use ($service, $chains, &$answers): void {
            $answers = $service->ofChains($chains);
        }));

        $key = fn (string $id): int => (int) $this->stored(Area::class)->where('public_id', $id)->value('id');
        $asked = static fn (array $answer): array => array_map(static fn (AreaRequirement $each): array => [$each->requirement->type->value, $each->requirement->document_id, $each->areaKey], $answer);
        $inside = [['agreement', $shopRules->id, $key($shop)], ['agreement', $placeAgreement->id, $key($shop)], ['identityCheck', null, $key($top)]];
        $this->assertSame($inside, $asked($answers[0]), 'The bench asks what the shop and the top list, the nearest first, each once.');
        $this->assertSame($inside, $asked($answers[1]));
        $this->assertSame([['agreement', $roomRules->id, $key($room)], ['agreement', $placeAgreement->id, $key($top)], ['identityCheck', null, $key($top)]], $asked($answers[2]));

        $nowhere = $asked($answers[3]);
        $ours = array_values(array_filter($nowhere, static fn (array $each): bool => $each[0] === 'agreement' && in_array($each[1], [$placeAgreement->id, $shopRules->id, $roomRules->id, $otherSite->id, $retiredSite->id], true)));
        $this->assertSame([['agreement', $placeAgreement->id, $key($top)], ['agreement', $otherSite->id, $key($otherTop)]], $ours, 'A place in no area asks the top areas\' lists, by the area\'s row key, and nothing of a retired one or of an area inside.');
        $this->assertCount(1, array_filter($nowhere, static fn (array $each): bool => $each[0] === RequirementType::IdentityCheck->value), 'The ID check is asked once.');
        $this->assertSame(count($nowhere), count(array_unique(array_map(static fn (array $each): string => $each[0].':'.$each[1], $nowhere))), 'Each agreement is asked once.');

        $this->assertSame(self::STATEMENTS_OF_AREA_REQUIREMENTS, $this->statementsOf(static fn (): array => $service->ofChains([$chains[0]])));
        $this->assertSame(self::STATEMENTS_OF_AREA_REQUIREMENTS, $this->statementsOf(static fn (): array => $service->ofChains([new AreaChain([])])));
    }

    /**
     * Set an area's list through the operation.
     *
     * @param  array<string, string>  $as  Who sets it.
     * @param  string  $id  The area.
     * @param  list<array<string, string>>  $requirements  The list.
     */
    private function set(array $as, string $id, array $requirements): void
    {
        $this->callOperationFromRead('PUT', '/api/v1/areas/'.$id.'/requirements', ['certifications' => [], 'requirements' => $requirements], $as)->assertStatus(200);
    }

    /**
     * An agreement as a list sends it.
     *
     * @param  Document  $agreement  The agreement.
     * @return array<string, string>
     */
    private function agreed(Document $agreement): array
    {
        return ['type' => 'agreement', 'documentId' => $agreement->public_id];
    }

    /**
     * An area's chain, as the reads build it.
     *
     * @param  string  $id  The area.
     */
    private function chainOf(string $id): AreaChain
    {
        $area = $this->stored(Area::class)->where('public_id', $id)->sole();
        $this->assertInstanceOf(Area::class, $area);

        return $area->chain();
    }

    /**
     * How many statements some work reads.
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
