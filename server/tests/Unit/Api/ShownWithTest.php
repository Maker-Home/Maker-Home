<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Services\Contract\TypeSchemas;
use App\Support\Api\AnswerWriter;
use App\Support\Api\Caller;
use App\Support\Contract\ContractError;
use App\Support\Contract\ContractFrame;
use App\Support\Contract\SchemaRegistry;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;
use Tests\Support\Api\ScriptedPermissionAnswer;
use Tests\TestCase;
use Tests\Unit\Contract\Samples\SketchReview;
use Tests\Unit\Contract\Samples\SketchReviewAlways;

/**
 * A field shown with a permission (docs/codingStandards.md, Declaring an operation; docs/design.md R581):
 * the answer writer leaves it out for a caller who does not hold the permission for every record and
 * writes it, null or not, for one who does; the contract names the permission and never requires the
 * field; and a field said to be both always there and shown with a permission stops the generator.
 */
final class ShownWithTest extends TestCase
{
    public function test_the_field_is_left_out_without_the_permission_and_written_null_or_not_with_it(): void
    {
        $caller = new Caller(CredentialType::Token, PublicId::fromBits(str_repeat("\1", 16)), PublicId::fromBits(str_repeat("\2", 16)), [TokenScope::Everything]);
        $none = new SketchReview('A sketch', null);
        $some = new SketchReview('A sketch', 'The reviewer\'s note.');
        $permissions = new ScriptedPermissionAnswer;

        $this->assertSame(['title' => 'A sketch'], (new AnswerWriter($permissions))->fields($some, $caller));

        $permissions->hold($caller->personId ?? PublicId::fromBits(str_repeat("\2", 16)), Permission::MoneyDisputeView);
        $this->assertSame(['title' => 'A sketch', 'review' => null], (new AnswerWriter($permissions))->fields($none, $caller), 'Null where it has no value, never left out.');
        $this->assertSame(['title' => 'A sketch', 'review' => 'The reviewer\'s note.'], (new AnswerWriter($permissions))->fields($some, $caller));
    }

    public function test_a_field_shown_with_several_permissions_is_given_to_a_holder_of_any_one_of_them(): void
    {
        $caller = new Caller(CredentialType::Token, PublicId::fromBits(str_repeat("\1", 16)), PublicId::fromBits(str_repeat("\2", 16)), [TokenScope::Everything]);
        $answer = new readonly class('A sketch')
        {
            /**
             * @param  string  $review  Shown to a holder of either permission.
             */
            public function __construct(#[ShownWith(Permission::EventsCourseView, Permission::EventsCourseMineView, Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete)] public string $review) {}
        };
        $permissions = new ScriptedPermissionAnswer;

        $this->assertSame([], (new AnswerWriter($permissions))->fields($answer, $caller));

        $permissions->hold($caller->personId ?? PublicId::fromBits(str_repeat("\2", 16)), Permission::EventsCourseManage);
        $this->assertSame(['review' => 'A sketch'], (new AnswerWriter($permissions))->fields($answer, $caller));
    }

    public function test_the_contract_names_the_permission_and_never_requires_the_field(): void
    {
        $registry = new SchemaRegistry(ContractFrame::SCHEMAS);
        $this->app->make(TypeSchemas::class)->resource(SketchReview::class, $registry);
        $schema = $registry->all()['sketchReview'];

        $this->assertSame(['title'], $schema['required']);
        $this->assertSame(['money.dispute.view'], $schema['properties']['review']['x-shownWith'], 'One permission is written as a list of one.');
        $this->assertArrayNotHasKey('x-shownWith', $schema['properties']['title']);
    }

    public function test_a_field_both_always_there_and_shown_with_a_permission_stops_the_generator(): void
    {
        $this->expectException(ContractError::class);

        $this->app->make(TypeSchemas::class)->resource(SketchReviewAlways::class, new SchemaRegistry(ContractFrame::SCHEMAS));
    }
}
