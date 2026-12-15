<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Relationship;
use App\Enums\Permissions\BuiltInHolder;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\CheckPermission;
use App\Services\Contract\PermissionCatalogue;
use App\Support\Api\OperationDeclaration;
use App\Support\Api\OperationDeclarations;
use App\Support\Contract\ContractError;
use App\Support\Contract\ContractFrame;
use App\Support\Permissions\PermissionDetails;
use App\Support\Permissions\RoutePermission;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;
use Tests\Support\Permissions\FormSamples;

/**
 * The catalogue of permissions is generated from what the operations declare (docs/design.md API-1, API-10, PRM-1,
 * PRM-15): every key some operation declares, by its route or by `AlsoAsks`, its group, whom a mine key is built
 * in for, the grid's rows, cells and ticks from the facts, and the text of the two enums, the same on a second
 * run. Each rule the declarations and the facts can break fails the generation, by name.
 */
final class PermissionCatalogueTest extends TestCase
{
    public function test_the_catalogue_holds_every_key_declared_with_its_group_its_place_and_whom_it_is_built_in_for(): void
    {
        $catalogues = $this->catalogue()->catalogues(self::operations());
        $permissions = $catalogues['permissions'];

        $this->assertSame(['events.event.mine.view', 'events.event.publish', 'events.event.sendTest', 'events.timeEntry.mine.start', 'members.dateOfBirth.edit', 'members.person.create',
            'members.person.merge', 'members.person.mine.view', 'members.person.reinstate', 'members.person.sendSetUpLink', 'members.person.suspend', 'members.person.view',
            'members.secondFactor.reset', 'system.globalAdmin'], array_keys($permissions), 'One row for each key some operation declares, by its route or by AlsoAsks.');
        $this->assertSame(['area' => 'members', 'group' => 'people', 'resource' => 'person', 'action' => 'view', 'words' => 'View people', 'sentence' => 'Everyone on record.',
            'meaning' => 'Read people\'s records.', 'mayBeLimitedTo' => ['area'], 'row' => 'people', 'column' => 'view'], $permissions['members.person.view']);
        $this->assertSame(['area' => 'members', 'group' => 'people', 'resource' => 'person', 'action' => 'view', 'words' => 'View people', 'meaning' => 'View people',
            'builtIn' => true, 'builtInFor' => ['own', 'payer']], $permissions['members.person.mine.view'], 'A mine key takes its twin\'s words and names its operations\' people.');
        $this->assertSame(['forEach' => ['eventId' => 'instructor', 'personId' => 'own'], 'title' => 'An instructor of the session, for their own entry'], $permissions['events.timeEntry.mine.start']['builtInFor'][0], 'A pair that must hold at once is one holder.');
        $this->assertSame('events', $permissions['events.timeEntry.mine.start']['group'], 'A resource no route names takes its group from the facts.');
        $this->assertSame(['memberships', 'sendSetUpLink', 'sendSetUpLink'], [$permissions['members.person.sendSetUpLink']['group'], $permissions['members.person.sendSetUpLink']['verb'], $permissions['members.person.sendSetUpLink']['tick']], 'A verb is drawn in the group of its own operation, on a tick of its row.');
        $this->assertArrayNotHasKey('column', $permissions['members.person.sendSetUpLink'], 'A verb is in no cell.');
        $this->assertSame(['row' => 'people', 'tick' => 'suspend'], array_intersect_key($permissions['members.person.reinstate'], ['row' => 1, 'tick' => 1]));
        $this->assertSame(['signIn', 'resetSecondFactor'], [$permissions['members.secondFactor.reset']['row'], $permissions['members.secondFactor.reset']['tick']], 'A permission of a second row is drawn there.');
        $this->assertTrue($permissions['events.event.mine.view']['builtIn']);
        $this->assertArrayNotHasKey('action', $permissions['system.globalAdmin'], 'All permissions is not a resource and an action.');
        $this->assertArrayNotHasKey('row', $permissions['system.globalAdmin']);
        $this->assertSame('All permissions', $permissions['system.globalAdmin']['words']);
    }

    public function test_good_standing_marks_its_key_and_the_rows_are_in_the_frames_order_with_their_cells_and_ticks(): void
    {
        $operations = [...self::operations(), ...self::read([
            ['GET', '/tools', 'Tools\\ListTools', [CheckPermission::byPath(inGoodStanding: true)]],
            ['GET', '/tools/{toolId}', 'Tools\\ReadTool', [CheckPermission::byPath(inGoodStanding: true)]],
            ['GET', '/people/{personId}/referralCode', 'People\\ReadPersonReferralCode', [CheckPermission::byPath(alsoFor: [BuiltInHolder::GoodStanding])]],
            ['GET', '/people/websiteDirectory', 'People\\SearchWebsiteDirectory', [CheckPermission::byPath(onlyFor: [BuiltInHolder::GoodStanding])]],
        ])];

        $catalogues = $this->catalogue()->catalogues($operations);

        $this->assertTrue($catalogues['permissions']['access.tool.view']['grantedInGoodStanding']);
        $this->assertArrayNotHasKey('builtIn', $catalogues['permissions']['access.tool.view'], 'Good standing beside a role leaves the key one a role is given.');
        $this->assertSame(['goodStanding'], $catalogues['permissions']['members.referralCode.mine.view']['builtInFor'], 'Good standing named as a holder gives the mine key, as a relationship does.');
        $this->assertArrayNotHasKey('grantedInGoodStanding', $catalogues['permissions']['members.referralCode.view']);
        $this->assertSame(['grantedInGoodStanding' => true, 'builtIn' => true, 'builtInFor' => ['goodStanding']],
            array_intersect_key($catalogues['permissions']['members.websiteDirectory.view'], ['grantedInGoodStanding' => 1, 'builtIn' => 1, 'builtInFor' => 1, 'row' => 1]), 'Built in alone for good standing alone, the every-record key is built in and on no row.');
        $this->assertSame(['people', 'signIn', 'memberships', 'events', 'tools'], array_column($catalogues['permissionRows'], 'name'));
        $this->assertSame(['name' => 'people', 'title' => 'People', 'area' => 'members', 'group' => 'people', 'cells' => ['view' => 'See people and their records.'],
            'ticks' => [['name' => 'merge', 'label' => 'Merge', 'permissions' => ['members.person.merge']], ['name' => 'suspend', 'label' => 'Suspend', 'permissions' => ['members.person.suspend', 'members.person.reinstate'], 'sentence' => 'Suspend a person and reinstate them.']]],
            $catalogues['permissionRows'][0]);
        $this->assertSame(['name' => 'signIn', 'title' => 'Sign-in', 'area' => 'members', 'group' => 'people'], array_intersect_key($catalogues['permissionRows'][1], ['name' => 1, 'title' => 1, 'area' => 1, 'group' => 1]));
        $this->assertCount(89, $catalogues['verbs']);
        $this->assertSame(['name' => 'recordHandedOverMethods', 'label' => 'Record handed over methods'], $catalogues['verbs'][40]);
    }

    public function test_the_two_enums_are_written_from_the_declared_keys_and_a_second_run_writes_the_same(): void
    {
        $folder = sys_get_temp_dir().'/permissionCatalogue'.bin2hex(random_bytes(6));
        mkdir($folder);
        try {
            $this->catalogue()->write(self::operations(), $folder);
            $permission = (string) file_get_contents($folder.'/Permission.php');
            $resource = (string) file_get_contents($folder.'/PermissionResource.php');
            $this->catalogue()->write(self::operations(), $folder);

            $this->assertSame($permission, file_get_contents($folder.'/Permission.php'), 'A second run writes the same.');
            $this->assertSame($resource, file_get_contents($folder.'/PermissionResource.php'));
        } finally {
            array_map(unlink(...), glob($folder.'/*') ?: []);
            rmdir($folder);
        }
        $this->assertStringContainsString(PermissionCatalogue::GENERATED, $permission);
        $this->assertStringContainsString("    case MembersPersonMineView = 'members.person.mine.view';", $permission);
        $this->assertStringContainsString("            self::MembersPersonMineView => ['own', 'payer'],", $permission);
        $this->assertStringContainsString("            self::EventsTimeEntryMineStart => [['forEach' => ['eventId' => 'instructor', 'personId' => 'own']]],", $permission);
        $this->assertStringContainsString("    case MembersSecondFactor = 'members.secondFactor';", $resource);
        $this->assertStringContainsString("            self::EventsTimeEntry => 'events',", $resource);
        $this->assertStringNotContainsString('SystemGlobalAdmin', $resource, 'A key that is not a resource and an action has no resource.');
        foreach ([$permission, $resource] as $text) {
            $this->assertNotNull((new ParserFactory)->createForNewestSupportedVersion()->parse($text), 'Each is PHP.');
        }
    }

    public function test_a_resource_s_group_is_the_tag_of_its_collection_or_record_whatever_the_order_of_the_routes(): void
    {
        $forwards = $this->catalogue()->catalogues(self::operations())['permissions'];
        $backwards = $this->catalogue()->catalogues(array_reverse(self::operations()))['permissions'];

        $this->assertSame('people', $forwards['members.person.view']['group']);
        $this->assertSame('people', $backwards['members.person.view']['group'], 'A custom method filed under another tag does not place its record\'s resource.');
        $this->assertSame('memberships', $backwards['members.person.sendSetUpLink']['group'], 'A verb is still drawn in the group of its own operation.');
        $this->assertSame($forwards, $backwards);
    }

    public function test_one_key_has_one_set_of_holders_across_its_operations(): void
    {
        $standing = [...self::operations(), ...self::read([
            ['GET', '/tools', 'Tools\\ListTools', [CheckPermission::byPath(inGoodStanding: true)]],
            ['GET', '/tools/{toolId}', 'Tools\\ReadTool', [CheckPermission::byPath()]],
        ])];
        $alone = [...self::operations(), ...self::read([
            ['GET', '/tools', 'Tools\\ListTools', [CheckPermission::byPath()]],
            ['GET', '/tools/{toolId}', 'Tools\\ReadTool', [CheckPermission::byPath(resource: 'tool', onlyFor: [BuiltInHolder::GoodStanding])]],
        ])];
        $signedIn = [...self::operations(), ...self::read([
            ['GET', '/people/current/tokens', 'People\\ListOwnTokens', [CheckPermission::byPath(onlyFor: [BuiltInHolder::SignedIn])]],
            ['GET', '/people/{personId}/tokens', 'People\\ListPersonTokens', [CheckPermission::byPath(onlyFor: [Relationship::Own])]],
        ])];
        $sameInAnotherOrder = [...self::operations(), ...self::read([
            ['GET', '/people/{personId}/z', 'People\\ReadPersonZ', [CheckPermission::byPath(resource: 'person', alsoFor: [Relationship::Payer, Relationship::Own])]],
        ])];

        $this->assertContains('readTool: does not say good standing gives access.tool.view, which listTools does', $this->problems(self::getDetails(), $standing), 'Good standing given by one operation of a key and not another fails.');
        $this->assertContains('readTool: builds access.tool.view in alone, which listTools lets a role be given', $this->problems(self::getDetails(), $alone), 'A key a role can be given, built in alone for good standing elsewhere, fails.');
        $this->assertContains('listPersonTokens: names other people for members.token.mine.view than listOwnTokens does', $this->problems(self::getDetails(), $signedIn), 'Any signed-in person is a holder as a relationship is.');
        $this->assertSame([], $this->problems(self::getDetails(), $sameInAnotherOrder), 'The same holders named in another order are one set.');
        $nobody = [...self::operations(), ...self::read([['GET', '/people/{personId}/x', 'People\\ReadPersonX', [CheckPermission::byPath(resource: 'person', onlyFor: [])]]])];
        $this->assertContains('readPersonX: builds members.person.mine.view in for nobody', $this->problems(self::getDetails(), $nobody));
    }

    public function test_an_operation_built_in_for_fewer_of_its_mine_keys_people_names_only_those_and_leaves_the_keys_holders(): void
    {
        $fewer = static function (bool $first, Relationship ...$named): array {
            $read = self::read([['GET', '/people/{personId}/privatePhoto', 'People\\ReadPersonPrivatePhoto', [CheckPermission::byPath(resource: 'person', alsoFor: array_values($named), fewerFor: true)]]]);

            return $first ? [...$read, ...self::operations()] : [...self::operations(), ...$read];
        };

        foreach ([true, false] as $first) {
            $operations = $fewer($first, Relationship::Own);
            $this->assertSame([], $this->problems(self::getDetails(), $operations), 'Fewer of the key\'s people, each one its others name, is no disagreement.');
            $this->assertSame(['own', 'payer'], (new PermissionCatalogue(self::frame(), self::getDetails()))->catalogues($operations)['permissions']['members.person.mine.view']['builtInFor'], 'The key\'s holders are its other operations\', whichever comes first.');
        }
        $this->assertContains('readPersonPrivatePhoto: names people for members.person.mine.view that no other operation of it names', $this->problems(self::getDetails(), $fewer(false, Relationship::Own, Relationship::Guardian)));
        $unlisted = self::read([['GET', '/people/{personId}/fewer', 'People\\ReadPersonFewer', [CheckPermission::byPath(resource: 'person', alsoFor: [Relationship::Own], fewerFor: true)]]]);
        $this->assertContains('readPersonFewer: is built in for fewer of its key\'s people, which only an operation PermissionCatalogue::FEWER_FOR lists is', $this->problems(self::getDetails(), [...self::operations(), ...$unlisted]), 'Only the operations listed in one place may name fewer.');
        $unmarked = self::read([['GET', '/people/{personId}/privatePhoto', 'People\\ReadPersonPrivatePhoto', [CheckPermission::byPath(resource: 'person', alsoFor: [Relationship::Own, Relationship::Payer])]]]);
        $this->assertContains('readPersonPrivatePhoto: is listed in PermissionCatalogue::FEWER_FOR and is not declared fewerFor', $this->problems(self::getDetails(), [...self::operations(), ...$unmarked]));
    }

    public function test_each_rule_the_facts_and_the_declarations_break_fails_the_generation_by_name(): void
    {
        $details = self::getDetails();
        $cases = [
            'the facts\' meanings name members.person.list, which no operation declares' => new PermissionDetails(...[...self::detailArguments(), 'meanings' => ['members.person.list' => 'List.']]),
            'the tick Publish names permissions of two rows: events, people' => new PermissionDetails(...[...self::detailArguments(), 'ticks' => [...$details->ticks, ['tag' => 'events', 'label' => 'Publish', 'permissions' => ['events.event.publish', 'members.person.create'], 'sentence' => '']]]),
            'the tick Mine names members.person.mine.view, which is built in' => new PermissionDetails(...[...self::detailArguments(), 'ticks' => [...$details->ticks, ['tag' => 'people', 'label' => 'Mine', 'permissions' => ['members.person.mine.view'], 'sentence' => '']]]),
            'the second row of people names events.event.mine.view, which is built in' => new PermissionDetails(...[...self::detailArguments(), 'secondRows' => ['people' => ['title' => 'Sign-in', 'resources' => ['members.secondFactor'], 'permissions' => ['members.secondFactor.reset', 'events.event.mine.view']]]]),
            'events.event.publish is a verb a role can be given, on no tick of its row' => new PermissionDetails(...[...self::detailArguments(), 'ticks' => array_values(array_filter($details->ticks, static fn (array $tick): bool => $tick['label'] !== 'Publish'))]),
            'members.person.create is in no cell and on no tick: its column approve is none of view, create, edit, delete' => new PermissionDetails(...[...self::detailArguments(), 'columns' => ['members.person.create' => 'approve']]),
            'members.person.merge is on two ticks, merge and mergeAgain' => new PermissionDetails(...[...self::detailArguments(), 'ticks' => [...$details->ticks, ['tag' => 'people', 'label' => 'Merge again', 'permissions' => ['members.person.merge'], 'sentence' => '']]]),
            'the second row of people names the resource events.event, which is of the group events' => new PermissionDetails(...[...self::detailArguments(), 'secondRows' => ['people' => ['title' => 'Sign-in', 'resources' => ['members.secondFactor', 'events.event'], 'permissions' => ['members.secondFactor.reset']]]]),
            'the tick Nothing has nothing under it' => new PermissionDetails(...[...self::detailArguments(), 'ticks' => [...$details->ticks, ['tag' => 'people', 'label' => 'Nothing', 'permissions' => [], 'sentence' => '']]]),
            'the second row profileFields of events has nothing under it' => new PermissionDetails(...[...self::detailArguments(), 'secondRows' => [...$details->secondRows, 'events' => ['title' => 'Profile fields', 'resources' => [], 'permissions' => []]]]),
            'the cell people.delete has a sentence and is not drawn' => new PermissionDetails(...[...self::detailArguments(), 'cellSentences' => ['people.delete' => 'Delete people.']]),
            'the resource members.dateOfBirth of members.dateOfBirth.edit has no group: no route names it by its path, and the facts give it none' => new PermissionDetails(...[...self::detailArguments(), 'groups' => ['events.timeEntry' => 'events']]),
            'two ticks of the row people are named merge' => new PermissionDetails(...[...self::detailArguments(), 'ticks' => [...$details->ticks, ['tag' => 'people', 'label' => 'Merge', 'permissions' => ['members.person.create'], 'sentence' => '']]]),
            'members.person.create is drawn in two places: on the tick create and in a cell' => new PermissionDetails(...[...self::detailArguments(), 'ticks' => [...$details->ticks, ['tag' => 'people', 'label' => 'Create', 'permissions' => ['members.person.create'], 'sentence' => '']], 'columns' => ['members.person.create' => 'create']]),
            'the facts give the resource members.person a group, which its routes place in people' => new PermissionDetails(...[...self::detailArguments(), 'groups' => [...$details->groups, 'members.person' => 'people']]),
            'the facts\' groups name the resource members.plan, which no operation declares a key of' => new PermissionDetails(...[...self::detailArguments(), 'groups' => [...$details->groups, 'members.plan' => 'memberships']]),
            'the facts\' groups name the tag plans, which is no tag of the API' => new PermissionDetails(...[...self::detailArguments(), 'groups' => ['events.timeEntry' => 'plans', 'members.dateOfBirth' => 'people']]),
            'the facts\' nouns name the resource members.plan, which no operation declares a key of' => new PermissionDetails(...[...self::detailArguments(), 'nouns' => ['members.plan' => 'plans']]),
            'the facts\' second rows\' resources name the resource members.plan, which no operation declares a key of' => new PermissionDetails(...[...self::detailArguments(), 'secondRows' => ['people' => ['title' => 'Sign-in', 'resources' => ['members.secondFactor', 'members.plan'], 'permissions' => ['members.secondFactor.reset']]]]),
            'the facts\' second rows name the tag plans, which is no tag of the API' => new PermissionDetails(...[...self::detailArguments(), 'secondRows' => [...$details->secondRows, 'plans' => ['title' => 'Prices', 'resources' => [], 'permissions' => []]]]),
            'the facts\' ticks name the tag plans, which is no tag of the API' => new PermissionDetails(...[...self::detailArguments(), 'ticks' => [...$details->ticks, ['tag' => 'plans', 'label' => 'Create', 'permissions' => ['members.person.create'], 'sentence' => '']]]),
            'the tick Create is of the tag events, and names members.person.create, which is of the group people' => new PermissionDetails(...[...self::detailArguments(), 'ticks' => [...$details->ticks, ['tag' => 'events', 'label' => 'Create', 'permissions' => ['members.person.create'], 'sentence' => '']]]),
        ];
        foreach ($cases as $problem => $broken) {
            $this->assertContains($problem, $this->problems($broken, self::operations()));
        }
        $differing = [...self::operations(), ...self::read([['GET', '/people/{personId}/x', 'People\\ReadPersonX', [CheckPermission::byPath(resource: 'person', alsoFor: [Relationship::Guardian])]]])];
        $this->assertContains('readPersonX: names other people for members.person.mine.view than readPerson does', $this->problems(self::getDetails(), $differing));
        $twoTags = [...self::operations(), ...self::read([['GET', '/people/{personId}', 'Memberships\\ReadMembershipPerson', [CheckPermission::byPath(alsoFor: [Relationship::Own, Relationship::Payer])]]])];
        $this->assertContains('the resource members.person is named at its collection or record by routes of several tags, people, memberships, and only a resource whose every key is built in, and whose Advanced block the facts place under one of those tags, may be: members.person.view, members.person.create, members.person.merge, members.person.suspend, members.person.reinstate, members.person.sendSetUpLink is not built in', $this->problems(self::getDetails(), $twoTags));
        $unknownAction = [...self::operations(), ...self::read([['GET', '/people', 'People\\ListPeopleAgain', [CheckPermission::byPath(), AlsoAsks::using('members.person.archive')]]])];
        $this->assertContains('members.person.archive is declared, and its action archive is neither a standard one nor a verb of the catalogue', $this->problems(self::getDetails(), $unknownAction), 'A key also asked whose action is no action is named, never thrown.');
    }

    /**
     * The problems a generation fails with.
     *
     * @param  PermissionDetails  $details  The facts.
     * @param  list<OperationDeclaration>  $operations  The operations.
     * @return list<string>
     */
    private function problems(PermissionDetails $details, array $operations): array
    {
        try {
            (new PermissionCatalogue(self::frame(), $details))->catalogues($operations);
        } catch (ContractError $failure) {
            return $failure->problems;
        }

        return [];
    }

    /**
     * The generator with the samples' frame and facts.
     */
    private function catalogue(): PermissionCatalogue
    {
        return new PermissionCatalogue(self::frame(), self::getDetails());
    }

    /**
     * The samples' tags: two in members, one in sessions, one in access and one in system.
     */
    private static function frame(): ContractFrame
    {
        return new ContractFrame([
            'people' => ['area' => Area::Members, 'title' => 'People', 'description' => 'People.'],
            'memberships' => ['area' => Area::Members, 'title' => 'Memberships', 'description' => 'Memberships.'],
            'events' => ['area' => Area::Events, 'title' => 'Events', 'description' => 'Events.'],
            'tools' => ['area' => Area::Access, 'title' => 'Tools', 'description' => 'Tools.'],
            'roles' => ['area' => Area::System, 'title' => 'Roles', 'description' => 'Roles.'],
        ]);
    }

    /**
     * The sample operations, read from their routes.
     *
     * @return list<OperationDeclaration>
     */
    private static function operations(): array
    {
        return self::read([
            ['GET', '/people', 'People\\ListPeople', [CheckPermission::byPath()]],
            ['GET', '/people/{personId}', 'People\\ReadPerson', [CheckPermission::byPath(alsoFor: [Relationship::Own, Relationship::Payer]), AlsoAsks::using('members.dateOfBirth.edit')]],
            ['POST', '/people', 'People\\CreatePerson', [CheckPermission::byPath()]],
            ['POST', '/people/{personId}/merge', 'People\\MergePeople', [CheckPermission::byPath()]],
            ['POST', '/people/{personId}/suspend', 'People\\SuspendPerson', [CheckPermission::byPath()]],
            ['POST', '/people/{personId}/reinstate', 'People\\ReinstatePerson', [CheckPermission::byPath()]],
            ['POST', '/people/{personId}/secondFactors/reset', 'People\\ResetSecondFactor', [CheckPermission::byPath()]],
            ['POST', '/people/{personId}/sendSetUpLink', 'Memberships\\SendMembershipPersonSetUpLink', [CheckPermission::byPath()]],
            ['POST', '/people/{personId}/roles', 'Roles\\GrantRole', [CheckPermission::allPermissions()]],
            ['GET', '/events/{eventId}', 'Events\\ReadEvent', [CheckPermission::byPath(onlyFor: [Relationship::Audience])]],
            ['POST', '/events/{eventId}/publish', 'Events\\PublishEvent', [CheckPermission::byPath()]],
            ['POST', '/events/{eventId}/sendTest', 'Events\\SendEventTest', [CheckPermission::byPath()]],
            ['POST', '/events/{eventId}/people/{personId}/start', 'Events\\StartClass', [CheckPermission::byPath(resource: 'timeEntry', onlyForEach: ['eventId' => Relationship::Instructor, 'personId' => Relationship::Own])]],
        ]);
    }

    /**
     * Operations read from routes registered for them.
     *
     * @param  list<array{0: string, 1: string, 2: string, 3: list<string>}>  $routes  Each route's method, path, controller and declarations.
     * @return list<OperationDeclaration>
     */
    private static function read(array $routes): array
    {
        $router = FormSamples::router();
        $declarations = new OperationDeclarations(new RoutePermission(self::frame(), $router));

        return array_map(static fn (array $route): OperationDeclaration => $declarations->read(FormSamples::add($router, ...$route)), $routes);
    }

    /**
     * The samples' facts.
     */
    private static function getDetails(): PermissionDetails
    {
        return new PermissionDetails(...self::detailArguments());
    }

    /**
     * The samples' facts, by the name of each.
     *
     * @return array<string, mixed>
     */
    private static function detailArguments(): array
    {
        return [
            'marks' => ['members.person.view' => ['mayBeLimitedTo' => ['area']]],
            'meanings' => ['members.person.view' => 'Read people\'s records.'],
            'words' => ['members.person.merge' => 'Merge people', 'system.globalAdmin' => 'All permissions'],
            'groups' => ['events.timeEntry' => 'events', 'members.dateOfBirth' => 'people', 'system.globalAdmin' => 'roles'],
            'secondRows' => ['people' => ['title' => 'Sign-in', 'resources' => ['members.secondFactor'], 'permissions' => ['members.secondFactor.reset']]],
            'ticks' => [
                ['tag' => 'people', 'label' => 'Merge', 'permissions' => ['members.person.merge'], 'sentence' => ''],
                ['tag' => 'people', 'label' => 'Suspend', 'permissions' => ['members.person.suspend', 'members.person.reinstate'], 'sentence' => 'Suspend a person and reinstate them.'],
                ['tag' => 'people', 'label' => 'Reset second factor', 'permissions' => ['members.secondFactor.reset'], 'sentence' => ''],
                ['tag' => 'events', 'label' => 'Publish', 'permissions' => ['events.event.publish'], 'sentence' => ''],
                ['tag' => 'events', 'label' => 'Send test', 'permissions' => ['events.event.sendTest'], 'sentence' => ''],
                ['tag' => 'memberships', 'label' => 'Send set-up link', 'permissions' => ['members.person.sendSetUpLink'], 'sentence' => ''],
            ],
            'cellSentences' => ['people.view' => 'See people and their records.'],
            'permissionSentences' => ['members.person.view' => 'Everyone on record.'],
            'nouns' => [],
            'columns' => [],
            'tickHeadings' => [],
        ];
    }
}
