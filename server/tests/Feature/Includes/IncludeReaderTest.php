<?php

declare(strict_types=1);

namespace Tests\Feature\Includes;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\CredentialType;
use App\Models\People\Person;
use App\Services\Includes\IncludeReader;
use App\Services\Includes\RecordIncludes;
use App\Support\Api\Caller;
use App\Support\Api\RequestMemo;
use App\Support\Api\StandardRefusals;
use App\Support\Includes\Included;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Feature\People\PeopleOperationsTestCase;
use Tests\Support\Api\ScriptedReauthentications;
use Tests\Support\Includes\RecordPermissionsByKey;
use Tests\Support\Includes\SampleGrantedToSomeInclude;
use Tests\Support\Includes\SampleInclude;
use Tests\Support\Includes\SampleIncludedObject;
use Tests\Support\Includes\SampleRecordInclude;
use Tests\Support\MemoryLogger;

/**
 * The reader of includes, with sample includes (docs/design.md API-25, R578, R579): each outcome of its
 * steps, in the order of the enum: the permission for the record, the token's scope, whether it was
 * named, the reauthentication it asks, and what it gives, read under a savepoint that is rolled back.
 */
final class IncludeReaderTest extends PeopleOperationsTestCase
{
    private RecordPermissionsByKey $held;

    private ScriptedReauthentications $proven;

    private MemoryLogger $log;

    private Person $record;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->held = new RecordPermissionsByKey;
        $this->proven = new ScriptedReauthentications;
        $this->log = new MemoryLogger;
        $this->record = $this->person();
    }

    public function test_each_include_held_is_given_in_the_order_of_the_enum_and_offered(): void
    {
        $this->held->grant(Permission::MembersPersonListView);
        $this->held->grant(Permission::MembersPersonView);

        $included = $this->read([$this->sample(SampleInclude::Second, Permission::MembersPersonView), $this->sample(SampleInclude::First, Permission::MembersPersonListView)], [SampleInclude::Second, SampleInclude::First]);

        $this->assertSame(['first', 'second'], array_keys($included->values));
        $this->assertSame([SampleInclude::First, SampleInclude::Second], $included->includable);
        $this->assertSame([], $included->waiting);
        $this->assertInstanceOf(SampleIncludedObject::class, $included->values['first']);
    }

    public function test_an_include_not_held_is_in_nothing_and_one_held_only_by_a_role_whose_powers_are_not_live_waits_if_named(): void
    {
        $this->held->grantNotLive(Permission::MembersPersonListView);
        $this->held->grantNotLive(Permission::MembersPersonView);
        $first = $this->sample(SampleInclude::First, Permission::MembersPersonListView);
        $third = $this->sample(SampleInclude::Third, Permission::MessagesMessageView);

        $included = $this->read([$first, $this->sample(SampleInclude::Second, Permission::MembersPersonView), $third], [SampleInclude::First, SampleInclude::Third]);

        $this->assertSame([], $included->values);
        $this->assertSame([SampleInclude::First, SampleInclude::Second], $included->includable, 'Held by a role whose powers are not live, it may be given, named or not; not held, it is in nothing.');
        $this->assertSame([SampleInclude::First], $included->waiting, 'Only one named waits.');
        $this->assertSame(0, $first->given + $third->given, 'Neither is asked.');
    }

    public function test_a_token_without_its_scope_leaves_it_out_and_a_key_alone_consults_no_scope(): void
    {
        $this->held->grant(Permission::MembersPersonListView);
        $includes = [$this->sample(SampleInclude::First, Permission::MembersPersonListView, scopes: [TokenScope::Everything])];
        $link = new Caller(CredentialType::Link, $this->record->publicId(), $this->ids->next(), [TokenScope::PayLink]);
        $key = new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->ids->next());

        $byToken = $this->read($includes, [SampleInclude::First], $link);
        $byKey = $this->read($includes, [SampleInclude::First], $key);

        $this->assertSame([[], []], [$byToken->includable, array_keys($byToken->values)]);
        $this->assertSame([[SampleInclude::First], ['first']], [$byKey->includable, array_keys($byKey->values)]);
    }

    public function test_one_that_names_a_class_the_caller_is_not_shown_is_in_nothing_and_the_classes_are_asked_once(): void
    {
        $this->held->grant(Permission::MembersSignInSessionView);
        $this->held->grant(Permission::MembersPersonalTokenView);
        $this->held->grant(Permission::MembersPersonView);
        $this->held->hideClass(VisibilityClass::Private);
        $sessions = $this->sample(SampleInclude::First, Permission::MembersSignInSessionView, namesClass: VisibilityClass::Private);
        $tokens = $this->sample(SampleInclude::Second, Permission::MembersPersonalTokenView, namesClass: VisibilityClass::Private);

        $included = $this->read([$sessions, $tokens, $this->sample(SampleInclude::Third, Permission::MembersPersonView, namesClass: VisibilityClass::Profile)], [SampleInclude::First, SampleInclude::Second, SampleInclude::Third]);

        $this->assertSame([[SampleInclude::Third], ['third'], []], [$included->includable, array_keys($included->values), $included->waiting], 'The class not shown leaves both out of everything.');
        $this->assertSame(0, $sessions->given + $tokens->given, 'Neither is asked.');
        $this->assertSame(1, $this->held->classesAsked, 'The classes are asked once a call.');
    }

    public function test_one_not_for_this_caller_is_in_nothing_is_not_asked_and_logs_no_fault(): void
    {
        $this->held->grant(Permission::MembersPersonListView);
        $this->held->grant(Permission::MembersPersonView);
        $notGiven = new SampleGrantedToSomeInclude($this->sample(SampleInclude::First, Permission::MembersPersonListView), false);
        $given = new SampleGrantedToSomeInclude($this->sample(SampleInclude::Second, Permission::MembersPersonView), true);

        $included = $this->read([$notGiven, $given], [SampleInclude::First, SampleInclude::Second]);

        $this->assertSame([[SampleInclude::Second], ['second'], []], [$included->includable, array_keys($included->values), $included->waiting], 'One not for this caller is in nothing, as a class not shown is.');
        $this->assertSame(0, $notGiven->sample->given, 'It is not asked to give.');
        $this->assertSame([], $this->log->entries(), 'No fault is logged.');
    }

    public function test_one_not_named_is_offered_and_not_asked(): void
    {
        $this->held->grant(Permission::MembersPersonListView);
        $this->held->grant(Permission::MembersPersonView);
        $first = $this->sample(SampleInclude::First, Permission::MembersPersonListView);

        $included = $this->read([$first, $this->sample(SampleInclude::Second, Permission::MembersPersonView)], [SampleInclude::Second]);

        $this->assertSame([[SampleInclude::First, SampleInclude::Second], ['second'], []], [$included->includable, array_keys($included->values), $included->waiting]);
        $this->assertSame(0, $first->given);
    }

    public function test_one_that_asks_a_recent_reauthentication_waits_without_it_is_given_with_it_and_the_reauthentication_is_asked_once_a_call(): void
    {
        $this->held->grant(Permission::MembersPersonListView);
        $this->held->grant(Permission::MembersPersonView);
        $includes = [$this->sample(SampleInclude::First, Permission::MembersPersonListView, Reauthentication::Recent), $this->sample(SampleInclude::Second, Permission::MembersPersonView, Reauthentication::Recent)];

        $without = $this->read($includes, [SampleInclude::First, SampleInclude::Second]);
        $this->assertSame([SampleInclude::First, SampleInclude::Second], $without->waiting);
        $this->assertSame([], $without->values);
        $this->assertSame([[Reauthentication::Recent, 'listPeople', [$this->record->public_id]]], $this->proven->asked, 'Asked once a call, of the read and its record.');

        $this->proven->given = true;
        $with = $this->read($includes, [SampleInclude::First, SampleInclude::Second]);
        $this->assertSame([[], ['first', 'second']], [$with->waiting, array_keys($with->values)]);
    }

    public function test_one_that_throws_or_refuses_is_left_out_and_logged_while_the_others_answer(): void
    {
        $this->held->grant(Permission::MembersPersonListView);
        $this->held->grant(Permission::MembersPersonView);
        $this->held->grant(Permission::MessagesMessageView);
        $throws = new SampleRecordInclude(SampleInclude::First, Permission::MembersPersonListView, static fn (): object => throw new \RuntimeException('A secret in the message.'));
        $refuses = new SampleRecordInclude(SampleInclude::Second, Permission::MembersPersonView, static fn (): object => StandardRefusals::notFound());

        $included = $this->read([$throws, $refuses, $this->sample(SampleInclude::Third, Permission::MessagesMessageView)], [SampleInclude::First, SampleInclude::Second, SampleInclude::Third]);

        $this->assertSame(['third'], array_keys($included->values));
        $this->assertSame([SampleInclude::First, SampleInclude::Second, SampleInclude::Third], $included->includable, 'One that failed may be asked for again.');
        $this->assertSame([], $included->waiting);
        $this->assertSame([
            ['level' => 'error', 'message' => 'An include failed and is left out', 'context' => ['include' => 'first', 'fault' => \RuntimeException::class]],
            ['level' => 'error', 'message' => 'An include failed and is left out', 'context' => ['include' => 'second', 'fault' => 'App\Support\Refusal:notFound']],
        ], ApiTestCase::withoutTags($this->log->entries()));
        $this->assertStringNotContainsString('secret', (string) json_encode($this->log->entries()));
    }

    public function test_what_an_include_writes_is_rolled_back_and_the_call_s_transaction_goes_on(): void
    {
        $this->held->grant(Permission::MembersPersonListView);
        $this->held->grant(Permission::MembersPersonView);
        $written = 'Sample Written Person '.$this->ids->next()->value;
        $writes = new SampleRecordInclude(SampleInclude::First, Permission::MembersPersonListView, function () use ($written): object {
            $this->fixture->person(name: $written);

            return new SampleIncludedObject('It wrote.');
        });
        $throwsAfterWriting = new SampleRecordInclude(SampleInclude::Second, Permission::MembersPersonView, function () use ($written): object {
            $this->fixture->person(name: $written);

            throw new \RuntimeException('After writing.');
        });
        $own = 'Sample Own Person '.$this->ids->next()->value;

        $level = null;
        $included = $this->asSomeone(function () use ($writes, $throwsAfterWriting, $own, &$level): Included {
            return DB::transaction(function () use ($writes, $throwsAfterWriting, $own, &$level): Included {
                $read = $this->read([$writes, $throwsAfterWriting], [SampleInclude::First, SampleInclude::Second]);
                $level = DB::transactionLevel();
                $this->fixture->person(name: $own);

                return $read;
            });
        });

        $this->assertSame(['first'], array_keys($included->values), 'It is given what it answered.');
        $this->assertSame(1, $level, 'The call\'s own transaction is where it was.');
        $this->assertSame(0, $this->stored(Person::class)->where('display_name', $written)->count(), 'Nothing either include wrote is kept.');
        $this->assertSame(1, $this->stored(Person::class)->where('display_name', $own)->count(), 'What the call wrote itself is kept.');
    }

    /**
     * What the reader gives, with these includes added.
     *
     * @param  list<RecordInclude>  $includes  The includes.
     * @param  non-empty-list<SampleInclude>  $named  The names asked for.
     * @param  ?Caller  $caller  Who calls; the record's own person with a token of every scope when null.
     */
    private function read(array $includes, array $named, ?Caller $caller = null): Included
    {
        $registry = new RecordIncludes;
        foreach ($includes as $include) {
            /** @var SampleInclude $name */
            $name = $include->name();
            $registry->add($name, static fn (): RecordInclude => $include);
        }
        $reader = new IncludeReader($registry, $this->held, $this->proven, $this->app->make(ConnectionResolverInterface::class), $this->log, $this->app->make(RequestMemo::class));
        $caller ??= new Caller(CredentialType::Token, $this->record->publicId(), $this->ids->next(), [TokenScope::Everything]);

        return $reader->read($caller, $this->record, $this->record->publicId(), $named);
    }

    /**
     * A sample include that gives an object.
     *
     * @param  SampleInclude  $name  Its name.
     * @param  Permission  $permission  Its permission.
     * @param  Reauthentication  $reauthentication  The reauthentication it asks.
     * @param  non-empty-list<TokenScope>  $scopes  Its scopes.
     * @param  ?VisibilityClass  $namesClass  The private class of the person it names; null for none.
     */
    private function sample(SampleInclude $name, Permission $permission, Reauthentication $reauthentication = Reauthentication::None, array $scopes = [TokenScope::Everything], ?VisibilityClass $namesClass = null): SampleRecordInclude
    {
        return new SampleRecordInclude($name, $permission, static fn (): object => new SampleIncludedObject('A note.'), $reauthentication, $scopes, namesClass: $namesClass);
    }
}
