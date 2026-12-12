<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\NamedLock;
use App\Enums\Memberships\MembershipBiller;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Billing\BillingDays;
use App\Services\Memberships\MembershipDays;
use App\Services\People\UnmergedPeople;
use App\Support\CarbonClock;
use App\Support\People\PersonMerge;
use App\Support\System\SystemSettings;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\StaticSettings;

/**
 * The billing days while their migration is pending (docs/codingStandards.md, Database changes: code
 * survives a pending migration): with a connection that answers the table absent, a membership billed
 * here reads as having no day, nothing stops a merge and a merge moves nothing, and nothing else is asked
 * of the database, which a pure test has none of.
 */
final class BillingDaysPendingTest extends TestCase
{
    public function test_while_the_table_is_not_there_a_membership_has_no_day(): void
    {
        $billingDays = $this->billingDays($this->absent(1));
        $membership = new Membership(['billed_by' => MembershipBiller::Here, 'payer_person_id' => 7, 'household_id' => null]);

        $this->assertNull($billingDays->forMembership($membership));
    }

    public function test_while_the_table_is_not_there_a_merge_is_not_refused_and_moves_nothing(): void
    {
        $billingDays = $this->billingDays($this->absent(2));
        $from = new Person;
        $from->id = 11;
        $to = new Person;
        $to->id = 12;
        $merge = new PersonMerge($from, $to, null);

        $this->assertNull($billingDays->checkMerge($merge));
        $billingDays->moveReferences($merge);
    }

    /**
     * A connection that answers the table absent, asked exactly so many times and for nothing else.
     *
     * @param  int  $times  How many times it is asked.
     */
    private function absent(int $times): ConnectionInterface&MockObject
    {
        $connection = $this->createMock(ConnectionInterface::class);
        $connection->expects($this->exactly($times))->method('selectOne')->willReturn((object) ['present' => false]);
        $connection->expects($this->never())->method('table');
        $connection->expects($this->never())->method('insert');
        $connection->expects($this->never())->method('update');

        return $connection;
    }

    /**
     * The service over a connection, with nothing else of the application.
     *
     * @param  ConnectionInterface  $connection  The connection.
     */
    private function billingDays(ConnectionInterface $connection): BillingDays
    {
        $connections = $this->createStub(ConnectionResolverInterface::class);
        $connections->method('connection')->willReturn($connection);

        return new BillingDays(
            $connections,
            $this->createStub(NamedLock::class),
            $this->createStub(MembershipRepository::class),
            $this->createStub(MembershipStatuses::class),
            new UnmergedPeople($connections),
            new MembershipDays(new CarbonClock, new StaticSettings([SystemSettings::ORGANIZATION_TIME_ZONE => 'Etc/UTC'])),
        );
    }
}
