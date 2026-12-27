<?php

declare(strict_types=1);

namespace Tests\Feature\Areas;

use App\Models\Documents\Document;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Agreements\TestAgreements;

/**
 * The list of what a tool requires (ACC-30, API-5): the agreements and the ID check its area and each area above
 * list, the nearest first, cursor paged, read by whoever reads the tool.
 */
final class ToolRequirementListTest extends AreasTestCase
{
    public function test_the_list_pages_the_tools_chain_in_order_and_a_caller_who_may_not_read_the_tool_is_refused(): void
    {
        $this->freezeTime();
        $admin = $this->manager();
        [$top, $shop] = $this->chain($admin['headers'], 2);
        $houseRules = $this->agreement();
        $shopRules = $this->agreement();
        $this->set($admin['headers'], $top, [['type' => 'agreement', 'documentId' => $houseRules->public_id], ['type' => 'identityCheck']]);
        $this->set($admin['headers'], $shop, [['type' => 'agreement', 'documentId' => $shopRules->public_id]]);
        $tool = $this->tool($admin['headers'], $shop);

        $first = $this->page($tool, $admin['headers'], '?limit=2&returnTotalSize=true')->assertStatus(200);
        $this->assertSame([['agreement', $shopRules->public_id, $shop], ['agreement', $houseRules->public_id, $top]], self::rows($first), 'Its area\'s first, then the area above.');
        $this->assertSame(3, $first->json('totalSize'));
        $cursor = $first->json('nextCursor');
        $this->assertIsString($cursor);
        $second = $this->page($tool, $admin['headers'], '?limit=2&cursor='.rawurlencode($cursor))->assertStatus(200);
        $this->assertSame([['identityCheck', null, $top]], self::rows($second));
        $this->assertNull($second->json('nextCursor'));

        $this->page($tool, $this->callers->signedIn()['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    /**
     * One page of the tool's list.
     *
     * @param  string  $toolId  The tool.
     * @param  array<string, string>  $as  Who reads it.
     * @param  string  $query  The query, with its question mark; empty for none.
     * @return TestResponse<Response>
     */
    private function page(string $toolId, array $as, string $query = ''): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/tools/'.$toolId.'/requirements'.$query, headers: $as);
    }

    /**
     * A page's rows, each as its type, its agreement's id and the area it comes from.
     *
     * @param  TestResponse<Response>  $page  The page.
     * @return list<array{0: mixed, 1: mixed, 2: mixed}>
     */
    private static function rows(TestResponse $page): array
    {
        return array_map(static fn (array $item): array => [$item['type'], $item['document']['id'] ?? null, $item['from']['id'] ?? null], array_values((array) $page->json('items')));
    }

    /**
     * Set an area's list of requirements through its operation, with no certifications.
     *
     * @param  array<string, string>  $as  Who sets it.
     * @param  string  $areaId  The area.
     * @param  list<array<string, string>>  $requirements  The list.
     */
    private function set(array $as, string $areaId, array $requirements): void
    {
        $this->callOperationFromRead('PUT', '/api/v1/areas/'.$areaId.'/requirements', ['certifications' => [], 'requirements' => $requirements], $as)->assertStatus(200);
    }

    /**
     * An agreement of its own, made through the documents.
     */
    private function agreement(): Document
    {
        return $this->app->make(TestAgreements::class)->create('Agreement '.$this->ids->next()->value, 'The text.');
    }
}
