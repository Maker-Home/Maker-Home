<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Services\Contract\ClientGenerator;
use App\Services\Contract\ContractFiles;
use Tests\TestCase;

/**
 * A write's declaration of the record's version tag is written into the contract and the client
 * (docs/design.md API-26, API-1): a write that takes it takes `If-Match` as a required header, answers 412
 * `changedSinceRead` and 428 `ifMatchNeeded`, and is `x-ifMatch` with the name it is of; one that takes none
 * is `x-ifMatch` with its reason, and takes no header for it. The generated client gives each write that takes
 * it a required `$ifMatch` argument, and no other method.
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
}
