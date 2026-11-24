<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Enums\Catalogue\Area;
use App\Enums\RefusalType;
use App\Http\Middleware\KeepIdempotency;
use App\Services\Contract\SchemaValidator;
use App\Support\Api\PageRequest;
use App\Support\Api\RefusalResponse;
use App\Support\Contract\ContractFrame;
use PHPUnit\Framework\TestCase;

/**
 * What the contract promises a stranger beside its operations (docs/design.md APP-2, API-2, API-9,
 * SEC-49, LOG-2): how long a version keeps working once its replacement is announced, the origin rule
 * and the frontend's request id, in the frame the generator writes and in the contract that is served; and
 * the tags, each in one area of the catalogue with a title of its own, the areas in their order (PRM-1).
 */
final class ContractFrameTest extends TestCase
{
    public function test_the_description_promises_twelve_months_for_a_version_after_its_replacement_is_announced(): void
    {
        $this->assertStringContainsString('keeps working, unchanged, for twelve months from the day of that'."\nannouncement", ContractFrame::description());
    }

    public function test_the_description_states_the_origin_rule_and_the_frontends_request_id(): void
    {
        $this->assertStringContainsString('`Access-Control-Allow-Origin: *`', ContractFrame::description());
        $this->assertStringContainsString('carries no such header', ContractFrame::description());
        $this->assertStringContainsString('A frontend may send the id of its', ContractFrame::description());
    }

    public function test_the_description_states_the_blank_rule_no_schema_can_say_whole(): void
    {
        $this->assertStringContainsString('A blank string, empty or of spaces'."\nalone, is refused in every field", ContractFrame::description());
    }

    public function test_the_description_names_every_status_a_refusal_can_have(): void
    {
        foreach (RefusalType::cases() as $type) {
            $this->assertMatchesRegularExpression('/\\b'.RefusalResponse::statusOf($type).' [a-z]/', ContractFrame::description(), "The status of {$type->name}.");
        }
    }

    public function test_the_shared_parameters_hold_what_the_api_layer_checks(): void
    {
        $validator = new SchemaValidator;
        $key = ContractFrame::PARAMETERS[ContractFrame::IDEMPOTENCY_KEY]['schema'];
        foreach (['sample-key-0123456789', str_repeat('k', 128)] as $accepted) {
            $this->assertSame([], $validator->problems($accepted, $key, []), $accepted);
            $this->assertSame(1, preg_match('/'.KeepIdempotency::KEY_PATTERN.'/', $accepted));
        }
        foreach (['sample key 0123456789', 'sample-key-01234567é', 'short', str_repeat('k', 129)] as $refused) {
            $this->assertNotSame([], $validator->problems($refused, $key, []), $refused);
            $this->assertSame(0, preg_match('/'.KeepIdempotency::KEY_PATTERN.'/', $refused));
        }
        $limit = ContractFrame::PARAMETERS['limit']['schema'];
        $this->assertSame([PageRequest::DEFAULT_LIMIT, PageRequest::MAXIMUM_LIMIT], [$limit['default'], $limit['maximum']]);
    }

    public function test_the_served_contract_carries_the_same_description(): void
    {
        $contract = json_decode((string) file_get_contents(dirname(__DIR__, 4).'/api/openapi.json'), true, 512, JSON_THROW_ON_ERROR);

        $this->assertIsArray($contract);
        $this->assertSame(ContractFrame::description(), $contract['info']['description'] ?? null);
    }

    public function test_every_tag_declares_an_area_of_the_catalogue_and_a_title_of_its_own(): void
    {
        $titles = [];
        foreach (ContractFrame::TAGS as $tag => $declaration) {
            $this->assertInstanceOf(Area::class, $declaration['area'], $tag);
            $this->assertNotSame('', trim($declaration['title']), $tag);
            $this->assertNotSame('', trim($declaration['description']), $tag);
            $titles[] = $declaration['title'];
        }

        $this->assertSame(array_unique($titles), $titles, 'No two tags share a title.');
    }

    public function test_the_tags_stand_in_the_areas_order_with_no_areas_tags_split(): void
    {
        $areas = [];
        foreach (ContractFrame::TAGS as $declaration) {
            if ($areas === [] || end($areas) !== $declaration['area']) {
                $areas[] = $declaration['area'];
            }
        }

        $this->assertSame(Area::cases(), $areas);
    }

    public function test_a_frame_answers_the_area_and_title_of_a_tag_it_declares_and_refuses_another(): void
    {
        $frame = new ContractFrame(['sketches' => ['area' => Area::Events, 'title' => 'Sketches', 'description' => 'Sample sketches.']]);

        $this->assertSame(Area::Events, $frame->areaOf('sketches'));
        $this->assertSame('Sketches', $frame->titleOf('sketches'));
        $this->assertSame(Area::Members, (new ContractFrame)->areaOf('people'));
        $this->assertSame('Client apps', (new ContractFrame)->titleOf('clients'));
        foreach (['areaOf', 'titleOf'] as $method) {
            try {
                $frame->{$method}('people');
                $this->fail("{$method} answered for a tag the frame does not declare.");
            } catch (\LogicException $refused) {
                $this->assertStringContainsString('people', $refused->getMessage());
            }
        }
    }
}
