<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\CredentialKind;
use App\Http\Resources\Roles\PersonSummary;
use App\Support\Api\AnswerWriter;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\MayBeLeftOut;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use Tests\Support\Api\Operations\SampleAnswer;
use Tests\Support\Api\Operations\SampleChange;
use Tests\Support\Api\ScriptedPermissionAnswer;

/**
 * What an operation returns becomes its answer: typed fields in order, each value in its API form, a
 * person's fields only where the caller may see their class, and a record given whole or not at all.
 */
final class AnswerWriterTest extends TestCase
{
    private ScriptedPermissionAnswer $permissions;

    private Caller $caller;

    private PublicId $subject;

    #[\Override]
    protected function setUp(): void
    {
        $this->permissions = new ScriptedPermissionAnswer;
        $this->caller = new Caller(CredentialKind::Token, PublicId::fromBits(str_repeat("\1", 16)), PublicId::fromBits(str_repeat("\2", 16)), [TokenScope::Everything]);
        $this->subject = PublicId::fromBits(str_repeat("\3", 16));
    }

    public function test_a_field_outside_the_callers_visibility_classes_is_absent_and_a_nested_record_is_judged_for_its_own_person(): void
    {
        $this->permissions->see(PublicId::fromBits(str_repeat("\1", 16)), $this->subject, VisibilityClass::Name, VisibilityClass::Admin);
        $change = new SampleChange(new SampleAnswer($this->subject, 'Sample Person', 'a day', 'A note'), 2, 1);

        $fields = (new AnswerWriter($this->permissions))->fields($change, $this->caller);

        $this->assertEquals(['sample' => (object) ['id' => $this->subject->value, 'name' => 'Sample Person', 'note' => 'A note'], 'run' => 2, 'transactionLevel' => 1], $fields);
        $this->assertInstanceOf(\stdClass::class, $fields['sample']);
    }

    public function test_nobody_sees_no_field_of_a_person(): void
    {
        $fields = (new AnswerWriter($this->permissions))->fields(new SampleAnswer($this->subject, 'Sample Person', 'a day', null), Caller::nobody());

        $this->assertSame([], $fields);
    }

    public function test_values_take_their_api_form(): void
    {
        $moment = (new \DateTimeImmutable('now', new \DateTimeZone('-04:00')))->setTime(7, 8, 9);
        $answer = new readonly class($moment, [TokenScope::Everything, TokenScope::PersonalToken], PublicId::fromBits(str_repeat("\4", 16)))
        {
            /**
             * @param  \DateTimeImmutable  $at  A moment.
             * @param  list<TokenScope>  $scopes  A list of enum cases.
             * @param  PublicId  $id  An id.
             */
            public function __construct(public \DateTimeImmutable $at, public array $scopes, public PublicId $id) {}
        };

        $fields = (new AnswerWriter($this->permissions))->fields($answer, $this->caller);

        $this->assertSame(['at' => $moment->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d').'T11:08:09Z', 'scopes' => ['everything', 'personalToken'], 'id' => PublicId::fromBits(str_repeat("\4", 16))->value], $fields);
    }

    public function test_a_person_record_with_a_field_that_has_no_visibility_class_is_refused(): void
    {
        $answer = new readonly class($this->subject) implements PersonRecordAnswer
        {
            /**
             * @param  PublicId  $id  An id with no class.
             */
            public function __construct(public PublicId $id) {}

            /**
             * Whose.
             */
            #[\Override]
            public function belongsTo(): PublicId
            {
                return $this->id;
            }
        };

        $this->expectException(\LogicException::class);
        (new AnswerWriter($this->permissions))->fields($answer, $this->caller);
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
        $written = (new AnswerWriter($this->permissions))->write($answer, $request);

        $this->assertSame('{"map":{"a":1},"none":{},"kept":null}', $written->getContent());
    }

    public function test_a_record_with_no_field_the_caller_sees_is_an_empty_object(): void
    {
        $request = Request::create('/');
        $this->caller->keepOn($request);
        $written = (new AnswerWriter($this->permissions))->write(new SampleAnswer($this->subject, 'Sample Person', 'a day', null), $request);

        $this->assertSame('{}', $written->getContent());
    }

    public function test_a_refusal_is_the_one_envelope_and_null_is_no_content(): void
    {
        $writer = new AnswerWriter($this->permissions);
        $refused = $writer->write(new Refusal(RefusalCode::LastSystemAdmin, 'No.', 'The last one.', ['roleId' => 'Kept.']), Request::create('/'));
        $empty = $writer->write(null, Request::create('/'));

        $this->assertInstanceOf(RefusalResponse::class, $refused);
        $this->assertSame(409, $refused->getStatusCode());
        $this->assertSame('{"error":{"code":"lastSystemAdmin","message":"No.","devMessage":"The last one.","fields":{"roleId":"Kept."}}}', $refused->getContent());
        $this->assertSame(204, $empty->getStatusCode());
        $this->assertSame('', $empty->getContent());
    }

    public function test_a_list_leaves_out_an_item_whose_required_person_the_caller_may_not_name(): void
    {
        $other = PublicId::fromBits(str_repeat("\5", 16));
        $this->permissions->see(PublicId::fromBits(str_repeat("\1", 16)), $this->subject, VisibilityClass::Name);
        $list = $this->holdings([$this->holding($this->subject, 'Sample Person'), $this->holding($other, 'Hidden Person')]);

        $fields = (new AnswerWriter($this->permissions))->fields($list, $this->caller);

        $this->assertEquals(['items' => [(object) ['person' => (object) ['id' => $this->subject->value, 'name' => 'Sample Person'], 'note' => 'kept']]], $fields);
    }

    public function test_a_whole_answer_whose_required_person_the_caller_may_not_name_is_not_found(): void
    {
        $request = Request::create('/');
        $this->caller->keepOn($request);

        $written = (new AnswerWriter($this->permissions))->write($this->holding($this->subject, 'Hidden Person'), $request);

        $this->assertSame(404, $written->getStatusCode());
        $this->assertStringContainsString('"code":"notFound"', (string) $written->getContent());
        $this->assertStringNotContainsString('Hidden Person', (string) $written->getContent());
    }

    public function test_a_field_not_required_that_holds_a_record_not_given_is_left_out_and_the_rest_is_answered(): void
    {
        $answer = new readonly class($this->holding($this->subject, 'Hidden Person'))
        {
            /**
             * @param  object  $holding  A record that may be left out.
             */
            public function __construct(public object $holding, public string $kept = 'yes') {}
        };

        $fields = (new AnswerWriter($this->permissions))->fields($answer, $this->caller);

        $this->assertSame(['kept' => 'yes'], $fields);
    }

    /**
     * A holding that names its person whole, as the contract requires.
     *
     * @param  PublicId  $person  Whose it is.
     * @param  string  $name  Their name.
     */
    private function holding(PublicId $person, string $name): object
    {
        return new readonly class(new PersonSummary($person, $name))
        {
            /**
             * @param  PersonSummary  $person  The person, always there.
             */
            public function __construct(#[AlwaysPresent] public PersonSummary $person, public string $note = 'kept') {}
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
