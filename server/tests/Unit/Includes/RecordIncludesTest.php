<?php

declare(strict_types=1);

namespace Tests\Unit\Includes;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Services\Includes\RecordIncludes;
use Tests\Support\Includes\SampleInclude;
use Tests\Support\Includes\SampleIncludedObject;
use Tests\Support\Includes\SampleRecordInclude;
use Tests\TestCase;

/**
 * The registry of includes (docs/design.md API-25, R578): each read's includes in the order of its enum,
 * each made once and only when its read is asked, and each mistake in what an include declares refused.
 */
final class RecordIncludesTest extends TestCase
{
    public function test_the_includes_come_in_the_order_of_the_enum_whatever_order_they_were_added_in(): void
    {
        $includes = new RecordIncludes;
        $includes->add(SampleInclude::Third, static fn (): RecordInclude => self::sample(SampleInclude::Third));
        $includes->add(SampleInclude::First, static fn (): RecordInclude => self::sample(SampleInclude::First));

        $this->assertSame(['listPeople'], $includes->reads());
        $this->assertSame([SampleInclude::First, SampleInclude::Third], array_map(static fn (RecordInclude $include): mixed => $include->name(), $includes->of('listPeople')));
        $this->assertSame([], $includes->of('readPerson'), 'A read nobody added an include for has none.');
    }

    public function test_an_include_is_made_once_and_only_when_its_read_is_asked(): void
    {
        $includes = new RecordIncludes;
        $made = 0;
        $includes->add(SampleInclude::First, static function () use (&$made): RecordInclude {
            $made++;

            return self::sample(SampleInclude::First);
        });

        $this->assertSame(0, $made);
        $first = $includes->of('listPeople');
        $second = $includes->of('listPeople');
        $this->assertSame(1, $made);
        $this->assertSame($first, $second);
    }

    public function test_a_name_added_twice_is_refused(): void
    {
        $includes = new RecordIncludes;
        $includes->add(SampleInclude::First, static fn (): RecordInclude => self::sample(SampleInclude::First));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The include first of listPeople is added twice');
        $includes->add(SampleInclude::First, static fn (): RecordInclude => self::sample(SampleInclude::First));
    }

    public function test_each_include_that_does_not_declare_itself_whole_is_refused_when_it_is_made(): void
    {
        $give = static fn (): object => new \stdClass;
        $mistakes = [
            'made under another name' => [new SampleRecordInclude(SampleInclude::Second, Permission::MembersPersonListView, $give), 'The include added as first of listPeople gives second.'],
            'a reauthentication for each call' => [new SampleRecordInclude(SampleInclude::First, Permission::MembersPersonListView, $give, reauthentication: Reauthentication::Each), 'asks a reauthentication for each call'],
            'both a list and an object' => [new SampleRecordInclude(SampleInclude::First, Permission::MembersPersonListView, $give, resource: SampleIncludedObject::class), 'and not both or neither'],
            'neither a list nor an object' => [new SampleRecordInclude(SampleInclude::First, Permission::MembersPersonListView, $give, continuedBy: null, size: null), 'and not both or neither'],
            'a list with no size' => [new SampleRecordInclude(SampleInclude::First, Permission::MembersPersonListView, $give, size: null), 'declares a size from 1 to 200'],
            'a list too long' => [new SampleRecordInclude(SampleInclude::First, Permission::MembersPersonListView, $give, size: 201), 'declares a size from 1 to 200'],
            'an object with a size' => [new SampleRecordInclude(SampleInclude::First, Permission::MembersPersonListView, $give, continuedBy: null, size: 10, resource: SampleIncludedObject::class), 'is an object, which has no size'],
        ];
        foreach ($mistakes as $mistake => [$include, $message]) {
            $includes = new RecordIncludes;
            $includes->add(SampleInclude::First, static fn (): RecordInclude => $include);
            try {
                $includes->of('listPeople');
                $this->fail("{$mistake} is made.");
            } catch (\LogicException $refused) {
                $this->assertStringContainsString($message, $refused->getMessage(), $mistake);
            }
        }
        $object = new RecordIncludes;
        $object->add(SampleInclude::First, static fn (): RecordInclude => new SampleRecordInclude(SampleInclude::First, Permission::MembersPersonListView, $give, continuedBy: null, size: null, resource: SampleIncludedObject::class));
        $this->assertCount(1, $object->of('listPeople'), 'An object with its resource and no size is made.');
    }

    public function test_the_application_adds_a_persons_seventeen_includes_and_an_accounts_three(): void
    {
        $includes = $this->app->make(RecordIncludes::class);

        $this->assertSame(['messages', 'agreements', 'identityChecks', 'affiliations', 'accessCards', 'certificationHoldings', 'signatureRequests', 'recurringItems', 'signInSessions', 'personalTokens', 'badgeEnrollments', 'registrations', 'noShows', 'note', 'violations', 'requirements', 'registrationBlocks'], array_map(static fn (RecordInclude $include): string => (string) $include->name()->value, $includes->of('readPerson')));
        $this->assertSame(['paymentMethods', 'invoices', 'payments'], array_map(static fn (RecordInclude $include): string => (string) $include->name()->value, $includes->of('readAccount')));
    }

    /**
     * A list include of a name.
     *
     * @param  SampleInclude  $name  Its name.
     */
    private static function sample(SampleInclude $name): RecordInclude
    {
        return new SampleRecordInclude($name, Permission::MembersPersonListView, static fn (): object => new \stdClass);
    }
}
