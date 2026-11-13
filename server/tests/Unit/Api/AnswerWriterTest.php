<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\CredentialKind;
use App\Support\Api\AnswerWriter;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use Tests\Support\Api\Operations\SampleAnswer;
use Tests\Support\Api\Operations\SampleChange;
use Tests\Support\Api\ScriptedPermissionAnswer;

/**
 * What an operation returns becomes its answer: typed fields in order, each value in its API form, and a
 * person's fields only where the caller may see their class.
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

        $this->assertSame(['sample' => ['id' => $this->subject->value, 'name' => 'Sample Person', 'note' => 'A note'], 'run' => 2, 'transactionLevel' => 1], $fields);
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

    public function test_a_map_is_refused_since_named_fields_are_a_resource_class(): void
    {
        $answer = new readonly class(['a' => 1])
        {
            /**
             * @param  array<string, int>  $map  A map.
             */
            public function __construct(public array $map) {}
        };

        $this->expectException(\LogicException::class);
        (new AnswerWriter($this->permissions))->fields($answer, $this->caller);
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
}
