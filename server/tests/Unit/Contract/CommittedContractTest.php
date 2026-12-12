<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Enums\WorkingTable;
use App\Services\Contract\ContractFiles;
use App\Services\Contract\ContractGenerator;
use App\Services\Contract\DeclaredTypes;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\RecordTag;
use App\Support\Contract\ContractFrame;
use App\Support\Contract\OutgoingWebhooks;
use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * The committed contract is what the code generates, byte for byte (docs/design.md API-1, D153, D171): a
 * change to an operation that was not written into `api/openapi.json`, an operation whose route is gone,
 * or a word edited by hand fails it. So is the map of the records the reads answer, which the version tags
 * read in place of the routes (API-26). Its words are written for a caller, so none names a table the server
 * keeps its working state in (D169, API-9).
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
final class CommittedContractTest extends TestCase
{
    public function test_the_committed_contract_is_what_the_code_generates(): void
    {
        $files = $this->app->make(ContractFiles::class);
        $generated = ContractFiles::encode($this->app->make(ContractGenerator::class)->generate($this->app->make(Router::class)->getRoutes()->getRoutes(), new ContractFrame));

        $this->assertSame($generated, file_get_contents($files->contractPath()), 'mh api generate writes api/openapi.json and the client again.');
    }

    public function test_the_committed_map_of_the_records_the_reads_answer_is_what_the_code_generates(): void
    {
        $answers = RecordTag::getResources($this->app->make(Router::class)->getRoutes()->getRoutes(), $this->app->make(OperationDeclarations::class), new DeclaredTypes);

        $this->assertSame(RecordTag::encodeResources($answers), file_get_contents($this->app->make(ContractFiles::class)->recordResourcesPath()), 'mh api generate writes server/bootstrap/recordResources.php again.');
    }

    public function test_a_request_places_every_tag_from_the_committed_map_as_the_routes_place_it(): void
    {
        $answers = RecordTag::getResources($this->app->make(Router::class)->getRoutes()->getRoutes(), $this->app->make(OperationDeclarations::class), new DeclaredTypes);
        $fromMap = RecordTag::fromMap($this->app->make(ContractFiles::class)->recordResourcesPath(), $this->app->make(OutgoingWebhooks::class));
        $fromRoutes = $this->app->make(RecordTag::class);

        $this->assertNotSame([], $answers);
        foreach (array_keys($answers) as $class) {
            $this->assertSame($fromRoutes->place($class), $fromMap->place($class), $class);
        }
    }

    public function test_no_words_of_the_committed_contract_name_a_working_table(): void
    {
        $named = [];
        foreach ($this->words(ContractFiles::read($this->app->make(ContractFiles::class)->contractPath()), '') as $where => $text) {
            foreach (WorkingTable::cases() as $table) {
                // A table of one word is also an ordinary word, and is a name only where it is written as code.
                $pattern = str_contains($table->value, '_') ? '/\\b'.preg_quote($table->value, '/').'\\b/' : '/`'.preg_quote($table->value, '/').'`/';
                if (preg_match($pattern, $text) === 1) {
                    $named[] = "{$where} names {$table->value}";
                }
            }
        }

        $this->assertSame([], $named, 'A caller is told what a thing is, never which table the server keeps it in.');
    }

    /**
     * Every text of a contract written for a reader: each description, summary, meaning, item, purpose and
     * note, by where it is.
     *
     * @param  array<mixed>  $node  A part of the contract.
     * @param  string  $where  Where the part is.
     * @return array<string, string>
     */
    private function words(array $node, string $where): array
    {
        $found = [];
        foreach ($node as $key => $value) {
            $place = $where === '' ? (string) $key : $where.'.'.$key;
            if (is_array($value)) {
                $found = [...$found, ...$this->words($value, $place)];
            } elseif (is_string($value) && in_array((string) $key, ['description', 'summary', 'meaning', 'item', 'purpose', 'note'], true)) {
                $found[$place] = $value;
            }
        }

        return $found;
    }
}
