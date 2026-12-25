<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Services\Contract\ClientGenerator;
use App\Services\Contract\ContractFiles;
use App\Support\Api\RecordTag;
use App\Support\Contract\ContractFrame;
use Tests\TestCase;

/**
 * A write's declaration of the record's version tag, `x-ifMatch`, as the contract and the client carry it, and the
 * tag an answer sends as `ETag` (API-26, API-1).
 */
final class IfMatchContractTest extends TestCase
{
    public function test_a_write_that_takes_the_tag_requires_if_match_and_answers_412_and_428_and_one_that_takes_none_says_why(): void
    {
        $contract = ContractFiles::read($this->app->make(ContractFiles::class)->contractPath());
        $guarded = $contract['paths']['/api/v1/documents/{documentId}']['patch'];
        $outside = $contract['paths']['/api/v1/documents']['post'];

        $this->assertSame(['of' => 'documentId'], $guarded['x-ifMatch']);
        $header = array_values(array_filter($guarded['parameters'], static fn (array $parameter): bool => ($parameter['name'] ?? null) === 'If-Match'));
        $this->assertCount(1, $header);
        $this->assertSame('header', $header[0]['in']);
        $this->assertTrue($header[0]['required']);
        $this->assertSame("The record's `etag` as it was read, asked of a caller who is given the record: the call is refused without it, and where the record has changed since.", $header[0]['description']);
        $this->assertSame(['changedSinceRead'], $guarded['responses']['412']['x-refusalCodes']);
        $this->assertSame(['ifMatchNeeded'], $guarded['responses']['428']['x-refusalCodes']);
        $this->assertSame(['none' => 'makesRecord'], $outside['x-ifMatch']);
        $this->assertSame([], array_values(array_filter($outside['parameters'], static fn (array $parameter): bool => ($parameter['name'] ?? null) === 'If-Match')));
        $this->assertArrayNotHasKey('412', $outside['responses']);
        $this->assertArrayNotHasKey('428', $outside['responses']);
    }

    public function test_the_client_gives_each_write_that_takes_the_tag_an_if_match_argument_and_no_other_method(): void
    {
        $contract = ContractFiles::read($this->app->make(ContractFiles::class)->contractPath());
        $guarded = [];
        foreach ($contract['paths'] as $item) {
            foreach ($item as $operation) {
                if (is_array($operation) && isset($operation['x-ifMatch']['of'])) {
                    $guarded[] = (string) $operation['operationId'];
                }
            }
        }
        sort($guarded);

        $client = $this->app->make(ClientGenerator::class)->files($contract)['ApiClient.php'];

        preg_match_all('/public function (\w+)\(([^)]*)\)/', $client, $methods, PREG_SET_ORDER);
        $taking = [];
        foreach ($methods as [, $name, $arguments]) {
            if (str_contains($arguments, '$ifMatch')) {
                $taking[] = $name;
                $this->assertStringContainsString('string $ifMatch', $arguments, "{$name} takes the tag as a string it cannot leave out.");
                $this->assertStringNotContainsString('?string $ifMatch', $arguments, "{$name} takes the tag as a string it cannot leave out.");
            }
        }
        sort($taking);
        $this->assertContains('changeDocument', $guarded);
        $this->assertSame($guarded, $taking);
        $this->assertStringContainsString("\$headers['If-Match'] = \$ifMatch;", $client);
    }

    public function test_every_success_declares_etag_exactly_where_its_json_answer_requires_a_top_level_etag(): void
    {
        $contract = ContractFiles::read($this->app->make(ContractFiles::class)->contractPath());
        $wrong = [];
        $declared = 0;
        foreach ($contract['paths'] as $path => $item) {
            foreach ($item as $method => $operation) {
                if (! is_array($operation) || ! isset($operation['responses'])) {
                    continue;
                }
                foreach ($operation['responses'] as $status => $response) {
                    if (! str_starts_with((string) $status, '2') || isset($response['$ref'])) {
                        continue;
                    }
                    $written = $response['content']['application/json']['schema'] ?? null;
                    $schema = self::resolved($contract, is_array($written) ? $written : null);
                    $tagged = in_array(RecordTag::FIELD, $schema['required'] ?? [], true) && isset($schema['properties'][RecordTag::FIELD]);
                    $sent = isset($response['headers']['ETag']);
                    $declared += $sent ? 1 : 0;
                    if ($tagged !== $sent) {
                        $wrong[] = "{$method} {$path} {$status}";
                    }
                    if ($sent) {
                        $this->assertSame(['$ref' => '#/components/headers/'.ContractFrame::ETAG], $response['headers']['ETag']);
                    }
                }
            }
        }

        $this->assertSame([], $wrong);
        $this->assertGreaterThan(0, $declared, 'The walk read answers that send the tag.');
        $this->assertSame(ContractFrame::HEADERS[ContractFrame::ETAG], $contract['components']['headers'][ContractFrame::ETAG]);
    }

    /**
     * A schema with its reference followed to the named schema; an empty one for none.
     *
     * @param  array<string, mixed>  $contract  The contract.
     * @param  ?array<string, mixed>  $schema  The schema as written; null for none.
     * @return array<string, mixed>
     */
    private static function resolved(array $contract, ?array $schema): array
    {
        while (is_array($schema) && isset($schema['$ref']) && is_string($schema['$ref'])) {
            $schema = $contract['components']['schemas'][substr($schema['$ref'], strlen('#/components/schemas/'))] ?? null;
        }

        return is_array($schema) ? $schema : [];
    }
}
