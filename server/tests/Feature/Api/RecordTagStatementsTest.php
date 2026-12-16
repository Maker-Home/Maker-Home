<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\ResponseWriter;
use App\Support\PublicId;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A record's version tag reads nothing (docs/design.md API-26): the answer writer hashes what it has just
 * written, so a read and a page of a list cost no statement for their tags, one row or fifty.
 */
final class RecordTagStatementsTest extends TestCase
{
    public function test_the_tags_of_a_read_and_of_a_page_cost_no_statement_however_many_rows(): void
    {
        $writer = $this->app->make(ResponseWriter::class);
        $request = Request::create('/');
        (new Caller(CredentialType::Token, PublicId::fromBytes(str_repeat("\1", 16)), PublicId::fromBytes(str_repeat("\2", 16)), [TokenScope::Everything]))->keepOn($request);
        // The first answer of a process reads what the routes answer, which is code and no statement.
        $writer->write($this->row(0), $request);

        $counts = [];
        foreach ([1, 50] as $rows) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $page = $writer->write(new Page(array_map($this->row(...), range(1, $rows)), null, null, null, null), $request);
            $read = $writer->write($this->row($rows), $request);
            $counts[$rows] = count(DB::getQueryLog());
            DB::disableQueryLog();
            $this->assertSame($rows, substr_count((string) $page->getContent(), '"etag":"\"l'));
            $this->assertNotNull($read->headers->get('ETag'));
        }

        $this->assertSame([1 => 0, 50 => 0], $counts);
    }

    /**
     * A record with an id, as a row or a read.
     *
     * @param  int  $number  Which.
     */
    private function row(int $number): object
    {
        return new readonly class(PublicId::fromBytes(str_pad((string) $number, 16, "\0")), 'Tool '.$number)
        {
            /**
             * @param  PublicId  $id  Its id.
             * @param  string  $name  Its name.
             */
            public function __construct(public PublicId $id, public string $name) {}
        };
    }
}
