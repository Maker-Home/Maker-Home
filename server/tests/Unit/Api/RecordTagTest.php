<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\Files\StoredFileType;
use App\Enums\People\PersonInclude;
use App\Support\Api\Caller;
use App\Support\Api\NoFieldsShownByRole;
use App\Support\Api\Page;
use App\Support\Api\RecordTag;
use App\Support\Api\ResourceFieldCatalogue;
use App\Support\Api\ResponseWriter;
use App\Support\Api\StoredResponse;
use App\Support\Api\VisibleClasses;
use App\Support\Contract\Derived;
use App\Support\Contract\IncludeDependent;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\ReadAlone;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use Tests\Support\Api\ScriptedAuthorizer;

/**
 * Every record an answer holds carries its version tag, made from the record and moved by what the caller is shown
 * (API-26, P6).
 */
final class RecordTagTest extends TestCase
{
    private ScriptedAuthorizer $permissions;

    private Caller $caller;

    #[\Override]
    protected function setUp(): void
    {
        $this->permissions = new ScriptedAuthorizer;
        $this->caller = new Caller(CredentialType::Token, PublicId::fromBytes(str_repeat("\1", 16)), PublicId::fromBytes(str_repeat("\2", 16)), [TokenScope::Everything]);
    }

    public function test_the_same_record_gives_the_same_tag_and_a_changed_field_moves_it(): void
    {
        $writer = $this->writer();

        $first = $writer->fields($this->tool('Lathe', 3), $this->caller);
        $again = $writer->fields($this->tool('Lathe', 3), $this->caller);
        $renamed = $writer->fields($this->tool('Mill', 3), $this->caller);

        $this->assertMatchesRegularExpression('/^"r[0-9a-f]{32}"$/', $first['etag']);
        $this->assertSame($first['etag'], $again['etag']);
        $this->assertNotSame($first['etag'], $renamed['etag']);
        $this->assertSame(['id', 'etag', 'name', 'seatsLeft'], array_keys($first), 'The tag is written right after the id.');
    }

    public function test_a_field_worked_out_at_each_read_is_written_and_does_not_move_the_tag(): void
    {
        $writer = $this->writer();

        $full = $writer->fields($this->tool('Lathe', 0), $this->caller);
        $open = $writer->fields($this->tool('Lathe', 5), $this->caller);

        $this->assertSame(5, $open['seatsLeft']);
        $this->assertSame($full['etag'], $open['etag']);
    }

    public function test_a_secret_shown_once_is_written_and_does_not_move_the_tag(): void
    {
        $writer = $this->writer();

        $shown = $writer->fields($this->subscription('sample-secret'), $this->caller);
        $read = $writer->fields($this->subscription(null), $this->caller);

        $this->assertSame('sample-secret', $shown['secret']);
        $this->assertArrayNotHasKey('secret', $read);
        $this->assertSame($read['etag'], $shown['etag'], 'The write that shows the secret answers the tag its read gives.');
    }

    public function test_a_nested_records_change_moves_its_own_tag_and_its_parents_and_its_tag_is_no_part_of_the_parents(): void
    {
        $writer = $this->writer();

        $first = $writer->fields($this->area('Wood shop', $this->tool('Lathe', 1)), $this->caller);
        $changed = $writer->fields($this->area('Wood shop', $this->tool('Mill', 1)), $this->caller);
        $seats = $writer->fields($this->area('Wood shop', $this->tool('Lathe', 4)), $this->caller);

        $this->assertNotSame($first['etag'], $changed['etag']);
        $this->assertNotSame($first['tool']->etag, $changed['tool']->etag);
        $this->assertSame($first['etag'], $seats['etag'], 'A field worked out at each read is left out at every depth.');
        $fingerprint = ['id' => $first['id'], 'name' => 'Wood shop', 'tool' => (object) ['id' => $first['tool']->id, 'name' => 'Lathe']];
        $this->assertSame($first['etag'], (new RecordTag)->tag($fingerprint, false), 'A nested record\'s content is in its parent\'s tag, and its tag is not.');
    }

    public function test_an_include_does_not_move_the_tag(): void
    {
        $writer = $this->writer();
        $person = fn (?array $included): object => new readonly class(PublicId::fromBytes(str_repeat("\7", 16)), 'Sample Person', $included)
        {
            /**
             * @param  PublicId  $id  Its id.
             * @param  string  $name  Its name.
             * @param  ?array<string, object>  $included  What a read that sent include gave.
             */
            public function __construct(public PublicId $id, public string $name, #[IncludeDependent(PersonInclude::class)] public ?array $included) {}
        };

        $plain = $writer->fields($person(null), $this->caller);
        $included = $writer->fields($person(['notes' => (object) ['count' => 2]]), $this->caller);

        $this->assertArrayHasKey('included', $included);
        $this->assertSame($plain['etag'], $included['etag']);
    }

    public function test_a_rows_tag_is_marked_as_a_row_and_made_without_what_a_row_leaves_out(): void
    {
        $writer = $this->writer();
        $read = $writer->fields($this->holding(['one']), $this->caller);
        $row = $writer->fields(new Page([$this->holding(['one'])], null, null, null, null), $this->caller)['items'][0];
        $otherRow = $writer->fields(new Page([$this->holding(['two'])], null, null, null, null), $this->caller)['items'][0];

        $this->assertStringStartsWith('"r', $read['etag']);
        $this->assertStringStartsWith('"l', $row->etag);
        $this->assertSame($row->etag, $otherRow->etag, 'A field a row leaves out is no part of the row\'s tag.');
        $this->assertSame((new RecordTag)->tag(['id' => $row->id, 'name' => 'Lathe'], true), $row->etag);
    }

    public function test_a_field_the_caller_is_not_shown_does_not_move_their_tag(): void
    {
        $writer = $this->writer();
        $review = fn (string $note): object => new readonly class(PublicId::fromBytes(str_repeat("\7", 16)), 'A sketch', $note)
        {
            /**
             * @param  PublicId  $id  Its id.
             * @param  string  $title  Its title.
             * @param  string  $note  Shown to a holder of the permission alone.
             */
            public function __construct(public PublicId $id, public string $title, #[ShownWith(Permission::MoneyDisputeView)] public string $note) {}
        };

        $before = $writer->fields($review('First.'), $this->caller);
        $after = $writer->fields($review('Second.'), $this->caller);
        $this->permissions->grant($this->caller->personId ?? PublicId::fromBytes(str_repeat("\2", 16)), Permission::MoneyDisputeView);
        $shown = $writer->fields($review('Second.'), $this->caller);

        $this->assertSame($before['etag'], $after['etag']);
        $this->assertNotSame($after['etag'], $shown['etag']);
    }

    public function test_a_record_named_by_a_key_or_by_nothing_of_its_own_carries_its_tag_in_its_place(): void
    {
        $keyed = new readonly class('Open late', 'doorHours')
        {
            /**
             * @param  string  $key  Its key.
             * @param  string  $value  Its value.
             */
            public function __construct(public string $value, public string $key) {}
        };
        $pathKeyed = new readonly class('Shop supplies', 'goods')
        {
            /**
             * @param  string  $name  Its name.
             * @param  string  $lineType  The key its read's path names it by.
             */
            public function __construct(public string $name, public string $lineType) {}
        };
        $read = $this->unnamed('A state');
        $row = $this->unnamed('A row');
        $writer = $this->writer([$read::class => null, $row::class => null, $pathKeyed::class => 'lineType']);

        $this->assertSame(['value', 'key', 'etag'], array_keys($writer->fields($keyed, $this->caller)));
        $this->assertSame(['name', 'lineType', 'etag'], array_keys($writer->fields($pathKeyed, $this->caller)));
        $this->assertSame(['etag', 'state'], array_keys($writer->fields($read, $this->caller)), 'The answer of a read, named by nothing of its own.');
        $this->assertSame(['etag', 'state'], array_keys((array) $writer->fields(new Page([$row], null, null, null, null), $this->caller)['items'][0]), 'The row of a list, named by nothing of its own.');
    }

    public function test_a_nested_record_named_by_nothing_and_a_page_carry_no_tag_and_a_file_carries_one(): void
    {
        $nested = $this->unnamed('Nested');
        $holder = new readonly class(PublicId::fromBytes(str_repeat("\7", 16)), $nested)
        {
            /**
             * @param  PublicId  $id  Its id.
             * @param  object  $part  A record named by nothing that no read answers.
             */
            public function __construct(public PublicId $id, public object $part) {}
        };
        $file = new readonly class(PublicId::fromBytes(str_repeat("\10", 16)), StoredFileType::Png)
        {
            /**
             * @param  PublicId  $id  Its id.
             * @param  StoredFileType  $type  What type of file its bytes are.
             */
            public function __construct(public PublicId $id, public StoredFileType $type) {}
        };
        $writer = $this->writer([$file::class => null]);

        $written = $writer->fields($holder, $this->caller);
        $page = $writer->fields(new Page([$holder], null, null, null, null), $this->caller);

        $this->assertArrayHasKey('etag', $written);
        $this->assertSame(['state'], array_keys((array) $written['part']));
        $this->assertSame(['items', 'nextCursor', 'previousCursor'], array_keys($page));
        $this->assertSame(['id', 'etag', 'type'], array_keys($writer->fields($file, $this->caller)), 'A file is a record of its own.');
    }

    public function test_an_answer_of_one_record_carries_its_tag_as_etag_and_a_page_carries_none(): void
    {
        $writer = $this->writer();
        $request = Request::create('/');
        $this->caller->keepOn($request);

        $read = $writer->write($this->tool('Lathe', 3), $request);
        $page = $writer->write(new Page([$this->tool('Lathe', 3)], null, null, null, null), $request);
        $kept = (new StoredResponse(str_repeat('d', 64), 201, 'application/json', (string) $read->getContent()))->response();

        $tag = json_decode((string) $read->getContent(), true, 8, JSON_THROW_ON_ERROR)['etag'];
        $this->assertSame($tag, $read->headers->get('ETag'));
        $this->assertNull($page->headers->get('ETag'));
        $this->assertSame($tag, $kept->headers->get('ETag'), 'A kept answer given again carries the tag read from its body.');
    }

    /**
     * A writer that knows these classes as the answers of reads and rows, each with the key its read's
     * path names, or null.
     *
     * @param  array<class-string, ?string>  $answers  The classes.
     */
    private function writer(array $answers = []): ResponseWriter
    {
        return new ResponseWriter($this->permissions, new NoFieldsShownByRole, new ResourceFieldCatalogue, new VisibleClasses, new RecordTag(static fn (): array => $answers));
    }

    /**
     * A tool with a field worked out at each read.
     *
     * @param  string  $name  Its name.
     * @param  int  $seatsLeft  Its seats left, worked out at each read.
     */
    private function tool(string $name, int $seatsLeft): object
    {
        return new readonly class(PublicId::fromBytes(str_repeat("\5", 16)), $name, $seatsLeft)
        {
            /**
             * @param  PublicId  $id  Its id.
             * @param  string  $name  Its name.
             * @param  int  $seatsLeft  Worked out at each read.
             */
            public function __construct(public PublicId $id, public string $name, #[Derived] public int $seatsLeft) {}
        };
    }

    /**
     * A record that carries a secret shown once, in the answer of the write that made it alone.
     *
     * @param  ?string  $secret  The secret; null for any other answer.
     */
    private function subscription(?string $secret): object
    {
        return new readonly class(PublicId::fromBytes(str_repeat("\11", 16)), $secret)
        {
            /**
             * @param  PublicId  $id  Its id.
             * @param  ?string  $secret  Shown once.
             */
            public function __construct(public PublicId $id, #[MayBeLeftOut, \SensitiveParameter] public ?string $secret) {}
        };
    }

    /**
     * An area that holds a tool.
     *
     * @param  string  $name  Its name.
     * @param  object  $tool  Its tool.
     */
    private function area(string $name, object $tool): object
    {
        return new readonly class(PublicId::fromBytes(str_repeat("\6", 16)), $name, $tool)
        {
            /**
             * @param  PublicId  $id  Its id.
             * @param  string  $name  Its name.
             * @param  object  $tool  A nested record.
             */
            public function __construct(public PublicId $id, public string $name, public object $tool) {}
        };
    }

    /**
     * A record named by nothing of its own: no id and no key. Each call makes a class of its own.
     *
     * @param  string  $state  Its one field.
     */
    private function unnamed(string $state): object
    {
        return match ($state) {
            'A state' => new readonly class($state)
            {
                /**
                 * @param  string  $state  Its state.
                 */
                public function __construct(public string $state) {}
            },
            'A row' => new readonly class($state)
            {
                /**
                 * @param  string  $state  Its state.
                 */
                public function __construct(public string $state) {}
            },
            default => new readonly class($state)
            {
                /**
                 * @param  string  $state  Its state.
                 */
                public function __construct(public string $state) {}
            },
        };
    }

    /**
     * A record with a field read alone.
     *
     * @param  list<string>  $held  What it holds, which a row leaves out.
     */
    private function holding(array $held): object
    {
        return new readonly class(PublicId::fromBytes(str_repeat("\7", 16)), 'Lathe', $held)
        {
            /**
             * @param  PublicId  $id  Its id.
             * @param  string  $name  Its name.
             * @param  list<string>  $held  A field read alone.
             */
            public function __construct(public PublicId $id, public string $name, #[ReadAlone] public array $held) {}
        };
    }
}
