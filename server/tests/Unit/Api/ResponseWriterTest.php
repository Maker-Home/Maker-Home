<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\CredentialType;
use App\Http\Resources\Reference;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\RefusalResponse;
use App\Support\Api\ResponsePeople;
use App\Support\Api\ResponseWriter;
use App\Support\Api\StandardRefusals;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\ReadAlone;
use App\Support\Contract\References;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use Tests\ApiTestCase;
use Tests\Support\Api\People\SampleChange;
use Tests\Support\Api\People\SampleResource;
use Tests\Support\Api\RecordingFieldsShown;
use Tests\Support\Api\ScriptedAuthorizer;

/**
 * What an operation returns becomes its answer: typed fields in order, each value in its API form, a
 * person's fields only where the caller may see their class, and a record given whole or not at all. A
 * person signed in is given every person a record mentions; a caller not signed in, here a link's token,
 * only a person it sees something of, as before.
 */
final class ResponseWriterTest extends TestCase
{
    private ScriptedAuthorizer $permissions;

    private Caller $caller;

    /** A link's token of the same person: a caller not signed in. */
    private Caller $link;

    private PublicId $subject;

    #[\Override]
    protected function setUp(): void
    {
        $this->permissions = new ScriptedAuthorizer;
        $this->caller = new Caller(CredentialType::Token, PublicId::fromBytes(str_repeat("\1", 16)), PublicId::fromBytes(str_repeat("\2", 16)), [TokenScope::Everything]);
        $this->link = new Caller(CredentialType::Link, PublicId::fromBytes(str_repeat("\1", 16)), PublicId::fromBytes(str_repeat("\2", 16)), [TokenScope::PayLink]);
        $this->subject = PublicId::fromBytes(str_repeat("\3", 16));
    }

    public function test_a_field_outside_the_callers_visibility_classes_is_absent_and_a_nested_record_is_judged_for_its_own_person(): void
    {
        $this->permissions->see(PublicId::fromBytes(str_repeat("\1", 16)), $this->subject, VisibilityClass::Admin);
        $change = new SampleChange(new SampleResource($this->subject, 'Sample Person', 'a day', 'A note'), 2, 1);

        $fields = (new ResponseWriter($this->permissions))->fields($change, $this->caller);

        $this->assertEquals(['sample' => (object) ['id' => $this->subject->value, 'name' => 'Sample Person', 'note' => 'A note'], 'run' => 2, 'transactionLevel' => 1], ApiTestCase::withoutTags($fields));
        $this->assertInstanceOf(\stdClass::class, $fields['sample']);
    }

    public function test_nobody_sees_no_field_of_a_person(): void
    {
        $fields = (new ResponseWriter($this->permissions))->fields(new SampleResource($this->subject, 'Sample Person', 'a day', null), Caller::nobody());

        $this->assertSame([], ApiTestCase::withoutTags($fields));
    }

    public function test_values_take_their_api_form(): void
    {
        $moment = (new \DateTimeImmutable('now', new \DateTimeZone('-04:00')))->setTime(7, 8, 9);
        $answer = new readonly class($moment, [TokenScope::Everything, TokenScope::PayLink], PublicId::fromBytes(str_repeat("\4", 16)))
        {
            /**
             * @param  \DateTimeImmutable  $at  A moment.
             * @param  list<TokenScope>  $scopes  A list of enum cases.
             * @param  PublicId  $id  An id.
             */
            public function __construct(public \DateTimeImmutable $at, public array $scopes, public PublicId $id) {}
        };

        $fields = (new ResponseWriter($this->permissions))->fields($answer, $this->caller);

        $this->assertSame(['at' => $moment->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d').'T11:08:09Z', 'scopes' => ['everything', 'payLink'], 'id' => PublicId::fromBytes(str_repeat("\4", 16))->value], ApiTestCase::withoutTags($fields));
    }

    public function test_a_field_with_a_visibility_class_on_a_record_that_is_no_persons_is_refused(): void
    {
        $answer = new readonly class('A note')
        {
            /**
             * @param  string  $note  A classed field outside a person's record.
             */
            public function __construct(#[Visibility(VisibilityClass::Admin)] public string $note) {}
        };

        $this->expectException(\LogicException::class);
        (new ResponseWriter($this->permissions))->fields($answer, $this->caller);
    }

    public function test_a_map_is_an_object_empty_or_not_and_a_null_left_out_field_is_absent(): void
    {
        $answer = new readonly class(['a' => 1], [], null, null)
        {
            /**
             * @param  array<string, int>  $map  A map.
             * @param  array<string, int>  $none  An empty map.
             * @param  ?string  $gone  Left out when null.
             * @param  ?string  $kept  Null as a value.
             */
            public function __construct(public array $map, public array $none, #[MayBeLeftOut] public ?string $gone, public ?string $kept) {}
        };

        $request = Request::create('/');
        $this->caller->keepOn($request);
        $written = (new ResponseWriter($this->permissions))->write($answer, $request);

        $this->assertSame('{"map":{"a":1},"none":{},"kept":null}', $written->getContent());
    }

    public function test_a_row_of_a_page_leaves_out_the_fields_read_alone_which_the_record_alone_gives(): void
    {
        $record = new readonly class('kept', ['one', 'two'])
        {
            /**
             * @param  string  $name  A field every row carries.
             * @param  list<string>  $held  A field read alone.
             */
            public function __construct(public string $name, #[ReadAlone] public array $held) {}
        };
        $writer = new ResponseWriter($this->permissions);

        $this->assertSame(['name' => 'kept', 'held' => ['one', 'two']], ApiTestCase::withoutTags($writer->fields($record, $this->caller)));
        $this->assertEquals(['items' => [(object) ['name' => 'kept']], 'nextCursor' => null, 'previousCursor' => null], ApiTestCase::withoutTags($writer->fields(new Page([$record], null, null, null, null), $this->caller)));
    }

    public function test_a_field_read_alone_left_null_is_left_out_of_a_row_and_is_a_mistake_anywhere_else(): void
    {
        $row = new readonly class('kept', null)
        {
            /**
             * @param  string  $name  A field every row carries.
             * @param  ?array<mixed>  $held  Null in PHP where it was not read.
             */
            public function __construct(
                public string $name,
                /** @var list<string> A field read alone, which a row is built without. */
                #[ReadAlone] public ?array $held,
            ) {}
        };
        $writer = new ResponseWriter($this->permissions);

        $this->assertEquals(['items' => [(object) ['name' => 'kept']], 'nextCursor' => null, 'previousCursor' => null], ApiTestCase::withoutTags($writer->fields(new Page([$row], null, null, null, null), $this->caller)));
        $this->expectException(\LogicException::class);
        $writer->fields($row, $this->caller);
    }

    public function test_a_record_with_no_field_a_caller_not_signed_in_sees_is_an_empty_object(): void
    {
        $request = Request::create('/');
        $this->link->keepOn($request);
        $written = (new ResponseWriter($this->permissions))->write(new SampleResource($this->subject, 'Sample Person', 'a day', null), $request);

        $this->assertEquals(new \stdClass, ApiTestCase::withoutTags(json_decode((string) $written->getContent(), false, 8, JSON_THROW_ON_ERROR)));
    }

    public function test_a_refusal_is_the_one_envelope_and_null_is_no_content(): void
    {
        $writer = new ResponseWriter($this->permissions);
        $refused = $writer->write(new Refusal(RefusalCode::LastSystemAdmin, 'No.', 'The last one.', ['roleId' => 'Kept.']), Request::create('/'));
        $empty = $writer->write(null, Request::create('/'));

        $this->assertInstanceOf(RefusalResponse::class, $refused);
        $this->assertSame(409, $refused->getStatusCode());
        $this->assertSame('{"error":{"code":"lastSystemAdmin","message":"No.","devMessage":"The last one.","fields":{"roleId":"Kept."}}}', $refused->getContent());
        $this->assertSame(204, $empty->getStatusCode());
        $this->assertSame('', $empty->getContent());
    }

    public function test_a_refusal_for_a_missing_permission_names_it_in_its_own_field_and_no_other_refusal_may(): void
    {
        $refused = (new ResponseWriter($this->permissions))->write(StandardRefusals::permissionMissing(Permission::SystemRoleView), Request::create('/'));

        $this->assertSame(403, $refused->getStatusCode());
        $this->assertSame('system.role.view', json_decode((string) $refused->getContent(), true, 8, JSON_THROW_ON_ERROR)['error']['permission']);
        $this->expectException(\InvalidArgumentException::class);
        new Refusal(RefusalCode::NotFound, 'No.', 'Not there.', permission: Permission::SystemRoleView);
    }

    public function test_a_list_leaves_out_for_a_caller_not_signed_in_an_item_whose_required_person_it_sees_nothing_of_and_names_both_to_a_person(): void
    {
        $other = PublicId::fromBytes(str_repeat("\5", 16));
        $this->permissions->see(PublicId::fromBytes(str_repeat("\1", 16)), $this->subject, VisibilityClass::Profile);
        $list = $this->holdings([$this->holding($this->subject, 'Sample Person'), $this->holding($other, 'Hidden Person')]);
        $writer = new ResponseWriter($this->permissions);

        $this->assertEquals(['items' => [(object) ['person' => (object) ['id' => $this->subject->value, 'name' => 'Sample Person'], 'note' => 'kept']]], ApiTestCase::withoutTags($writer->fields($list, $this->link)));
        $this->assertCount(2, ApiTestCase::withoutTags($writer->fields($list, $this->caller))['items']);
    }

    public function test_a_whole_answer_whose_required_person_a_caller_not_signed_in_sees_nothing_of_is_not_given(): void
    {
        $writer = new ResponseWriter($this->permissions);

        // The refusal it is answered with is the records' (RecordRefusalTest).
        $this->assertFalse($writer->gives($this->holding($this->subject, 'Hidden Person'), $this->link, false));
        $this->assertSame([], $writer->fields($this->holding($this->subject, 'Hidden Person'), $this->link));
    }

    public function test_a_field_that_may_be_left_out_and_holds_a_record_not_given_is_left_out_and_the_rest_is_answered(): void
    {
        $answer = new readonly class($this->holding($this->subject, 'Hidden Person'))
        {
            /**
             * @param  ?object  $holding  A record that may be left out.
             */
            public function __construct(#[MayBeLeftOut] public ?object $holding, public string $kept = 'yes') {}
        };

        $fields = (new ResponseWriter($this->permissions))->fields($answer, $this->link);

        $this->assertSame(['kept' => 'yes'], ApiTestCase::withoutTags($fields));
    }

    public function test_a_nullable_field_that_holds_a_record_not_given_is_answered_empty(): void
    {
        $answer = new readonly class($this->holding($this->subject, 'Hidden Person'))
        {
            /**
             * @param  ?object  $takenBy  A person named beside the answer's subject.
             */
            public function __construct(public ?object $takenBy, public string $kept = 'yes') {}
        };

        $fields = (new ResponseWriter($this->permissions))->fields($answer, $this->link);

        $this->assertSame(['takenBy' => null, 'kept' => 'yes'], ApiTestCase::withoutTags($fields));
    }

    public function test_a_required_field_that_holds_a_record_not_given_makes_the_whole_answer_not_given(): void
    {
        $answer = new readonly class(Reference::of((new Person)->forceFill(['public_id' => $this->subject->value, 'display_name' => 'Hidden Person'])))
        {
            /**
             * @param  Reference  $person  A record the contract requires, with no mark of its own.
             */
            public function __construct(#[References('person')] public Reference $person, public string $id = 'made') {}
        };
        $writer = new ResponseWriter($this->permissions);

        $this->assertFalse($writer->gives($answer, $this->link, false));
        $this->assertSame([], $writer->fields($answer, $this->link));
    }

    public function test_only_the_people_whose_records_are_written_are_counted(): void
    {
        $other = PublicId::fromBytes(str_repeat("\5", 16));
        $this->permissions->see(PublicId::fromBytes(str_repeat("\1", 16)), $this->subject, VisibilityClass::Profile);
        $request = Request::create('/');
        $this->link->keepOn($request);

        (new ResponseWriter($this->permissions))->write($this->holdings([new SampleResource($this->subject, 'Sample Person', 'a day', 'A note'), new SampleResource($other, 'Hidden Person', 'a day', 'A note')]), $request);
        $this->assertCount(1, ResponsePeople::classesOf($request));

        (new ResponseWriter($this->permissions))->write($this->holdings([new SampleResource($other, 'Hidden Person', 'a day', 'A note')]), $request);
        $this->assertCount(0, ResponsePeople::classesOf($request));
    }

    public function test_an_object_kept_from_json_stays_an_object_whatever_its_keys(): void
    {
        $tree = json_decode('{"empty":{},"numbered":{"0":1},"list":[{"1":true}]}', false, 64, JSON_THROW_ON_ERROR);
        $answer = new readonly class($tree)
        {
            /**
             * @param  \stdClass  $value  A JSON object.
             */
            public function __construct(public \stdClass $value) {}
        };
        $request = Request::create('/');
        $this->caller->keepOn($request);

        $written = (new ResponseWriter($this->permissions))->write($answer, $request);

        $this->assertSame('{"value":{"empty":{},"numbered":{"0":1},"list":[{"1":true}]}}', $written->getContent());
    }

    public function test_the_classes_of_another_person_s_fields_that_left_are_told_once_and_one_s_own_are_not(): void
    {
        $caller = PublicId::fromBytes(str_repeat("\1", 16));
        $this->permissions->see($caller, $this->subject, VisibilityClass::Admin);
        $this->permissions->see($caller, $caller);
        $shown = new RecordingFieldsShown;
        $request = Request::create('/');
        $this->caller->keepOn($request);
        $answer = $this->holdings([new SampleResource($this->subject, 'Sample Person', 'a day', 'A note'), new SampleResource($caller, 'Caller', 'a day', null)]);

        (new ResponseWriter($this->permissions, $shown))->write($answer, $request);
        (new ResponseWriter($this->permissions, $shown))->fields($answer, $this->caller);

        $this->assertSame([[$this->subject->value, ['admin']]], $shown->told);
    }

    public function test_one_writer_gives_a_second_caller_nothing_of_what_the_first_saw_of_a_person(): void
    {
        $this->permissions->see(PublicId::fromBytes(str_repeat("\1", 16)), $this->subject, VisibilityClass::Admin);
        $other = new Caller(CredentialType::Link, PublicId::fromBytes(str_repeat("\5", 16)), PublicId::fromBytes(str_repeat("\6", 16)), [TokenScope::PayLink]);
        $answer = new SampleResource($this->subject, 'Sample Person', 'a day', 'A note');
        $writer = new ResponseWriter($this->permissions);
        $request = Request::create('/');
        $other->keepOn($request);

        $this->assertSame(['id' => $this->subject->value, 'name' => 'Sample Person', 'note' => 'A note'], ApiTestCase::withoutTags($writer->fields($answer, $this->caller)));
        $this->assertSame([], ApiTestCase::withoutTags($writer->fields($answer, $other)));
        $this->assertSame(['id' => $this->subject->value, 'name' => 'Sample Person', 'note' => 'A note'], ApiTestCase::withoutTags($writer->fields($answer, $this->caller)));
        $this->assertEquals(new \stdClass, ApiTestCase::withoutTags(json_decode((string) $writer->write($answer, $request)->getContent(), false, 8, JSON_THROW_ON_ERROR)));
    }

    /**
     * A holding that names its person whole, as the contract requires.
     *
     * @param  PublicId  $person  Whose it is.
     * @param  string  $name  Their name.
     */
    private function holding(PublicId $person, string $name): object
    {
        return new readonly class(Reference::of((new Person)->forceFill(['public_id' => $person->value, 'display_name' => $name])))
        {
            /**
             * @param  Reference  $person  The person, always there.
             */
            public function __construct(#[AlwaysPresent] #[References('person')] public Reference $person, public string $note = 'kept') {}
        };
    }

    /**
     * A list of holdings.
     *
     * @param  list<object>  $items  The holdings.
     */
    private function holdings(array $items): object
    {
        return new readonly class($items)
        {
            /**
             * @param  list<object>  $items  The holdings.
             */
            public function __construct(public array $items) {}
        };
    }
}
