<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\PersonRepository;
use App\Contracts\People\SuspensionRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\PluginState;
use App\Enums\Notifications\LinkedBy;
use App\Enums\People\SuppressionReason;
use App\Models\Imports\ImportLink;
use App\Models\Integrations\PluginRecord;
use App\Models\Notifications\ChatAccount;
use App\Models\Notifications\UnlinkedChatAccount;
use App\Models\People\Person;
use App\Services\Notifications\SuppressionListService;
use App\Support\ActedBy;
use App\Support\People\UpdateDetailsRequest;
use Database\Fixtures\MembershipFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;

/**
 * What a page of the list of people costs (docs/design.md ADM-1, API-5): the same statements for fifty
 * people as for five, since each fact a row says beyond the name (the ways to reach the person, their
 * guardians and children, their sign-in, second factor, household, suspension and whether an import
 * source is in charge of them) is read once for the page; and a person's row says the same in a page of
 * fifty as in a page of five.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing
 * runs: `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class PeopleListStatementsTest extends PeopleOperationsTestCase
{
    /** The list, newest first. */
    private const string PATH = '/api/v1/people?sort=-createdAt&search=';

    public function test_a_page_of_fifty_costs_the_same_statements_as_a_page_of_five(): void
    {
        $this->freezeTime();
        $as = $this->signedIn($this->admin());
        $path = self::PATH.$this->tenFamilies().'&limit=';
        $this->callOperation('GET', $path.'50', headers: $as)->assertStatus(200);

        $five = $this->statementsOf(fn (): mixed => $this->callOperation('GET', $path.'5', headers: $as)->assertStatus(200)->assertJsonCount(5, 'items'));
        $fifty = $this->statementsOf(fn (): mixed => $this->callOperation('GET', $path.'50', headers: $as)->assertStatus(200)->assertJsonCount(50, 'items'));

        $this->assertSame($five, $fifty, 'A page of fifty costs what a page of five does.');
    }

    public function test_a_row_says_the_same_in_a_page_of_fifty_as_in_pages_of_five(): void
    {
        $this->freezeTime();
        $callers = ['an admin' => $this->signedIn($this->admin()), 'an admin who looks people up' => $this->signedIn($this->staff([Permission::MembersPersonListView, Permission::MembersPersonView]))];
        $family = self::PATH.$this->tenFamilies().'&limit=';

        foreach ($callers as $name => $as) {
            $whole = (array) $this->callOperation('GET', $family.'50', headers: $as)->assertStatus(200)->json('items');
            $walked = [];
            $path = $family.'5';
            for ($pages = 0; $pages < 10; $pages++) {
                $page = $this->callOperation('GET', $path, headers: $as)->assertStatus(200);
                $walked = [...$walked, ...(array) $page->json('items')];
                $path = $family.'5&cursor='.urlencode((string) $page->json('nextCursor'));
            }
            $this->assertCount(50, $whole);
            $this->assertSame($whole, $walked, "Each row {$name} is given is the same in either page.");
        }
    }

    /**
     * Ten families of five, the last made last: a guardian, their child, an adult of their household whom
     * the guardian suspended, a member with every detail, two chat accounts and one untied, a link from an
     * import source and an address on the do-not-send list, and a person who signs in. Each is named by a
     * word of the test's own, so the list searched by it holds them alone.
     *
     * @return string The word.
     */
    private function tenFamilies(): string
    {
        $word = 'Zq'.$this->unknownId();
        $records = $this->app->make(PersonRepository::class);
        $memberships = $this->app->make(MembershipFixture::class);
        $suspensions = $this->app->make(SuspensionRepository::class);
        $this->asSomeone(function () use ($memberships, $suspensions, $records, $word): void {
            $plugins = DB::transaction(function (): array {
                $plugins = [];
                foreach ([1, 2] as $each) {
                    $plugins[] = $plugin = new PluginRecord(['name' => "Chat {$each} ".$this->unknownId(), 'state' => PluginState::InUse, 'manifest_version' => '1.0.0', 'manifest_hash' => str_repeat('a', 64)]);
                    $plugin->save();
                }

                return $plugins;
            });
            for ($family = 0; $family < 10; $family++) {
                ['payer' => $guardian, 'adult' => $adult, 'minor' => $minor] = $this->fixture->household();
                $suspensions->suspend($adult, 'Sample suspension.', ActedBy::person($guardian));
                $member = $this->fixture->personWithEveryDetail();
                $memberships->inGoodStanding(null, $member);
                $this->reachedByChat($member, $plugins);
                foreach ([$guardian, $minor, $adult, $member, $this->fixture->withSignIn()] as $place => $person) {
                    $records->updateDetails($person, new UpdateDetailsRequest(displayName: "{$word} {$family}{$place}"));
                }
            }
        });

        return $word;
    }

    /**
     * Give a member a chat account at each of two transports and one untied from them, link them from an
     * import source, and put their address on the do-not-send list.
     *
     * @param  Person  $member  The member.
     * @param  list<PluginRecord>  $plugins  The transports; the first is also the import source.
     */
    private function reachedByChat(Person $member, array $plugins): void
    {
        DB::transaction(function () use ($member, $plugins): void {
            foreach ($plugins as $plugin) {
                (new ChatAccount(['person_id' => $member->id, 'plugin_id' => $plugin->id, 'account' => 'U'.$this->unknownId(), 'linked_by' => LinkedBy::Hand]))->save();
            }
            (new UnlinkedChatAccount(['person_id' => $member->id, 'plugin_id' => $plugins[0]->id, 'account' => 'X'.$this->unknownId()]))->save();
            (new ImportLink(['plugin_id' => $plugins[0]->id, 'type' => ImportLinkType::Person, 'source_reference' => 'p-'.$this->unknownId(), 'person_id' => $member->id]))->save();
            $this->app->make(SuppressionListService::class)->add((string) $this->app->make(PersonRepository::class)->getEmail($member)?->value, SuppressionReason::Complained, null);
        });
    }

    /**
     * How many statements something ran.
     *
     * @param  \Closure(): mixed  $work  What runs.
     */
    private function statementsOf(\Closure $work): int
    {
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $work();

        // The listener stays for the test, and what it counts later is not returned.
        return $count;
    }
}
