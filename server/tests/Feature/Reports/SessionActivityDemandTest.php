<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Permission;
use App\Enums\Sessions\SessionRegistration;
use App\Services\Memberships\MembershipDays;
use App\Support\Demand\DemandSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\SessionFixture;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Demand\DemandTestCase;

/**
 * Event activity marks each class whose program had unmet demand at the moment the run is for, by
 * the demand board's own rule (docs/design.md REP-10, REP-4): true for a class whose last session began with
 * a place waiting, false for one whose program had no unmet demand, and empty for an event that is not a
 * class; and empty for every row to a reader who does not see every program's demand.
 *
 * Its test takes seconds, so is in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class SessionActivityDemandTest extends DemandTestCase
{
    #[Group('slow')]
    public function test_a_class_is_marked_by_whether_its_program_had_unmet_demand(): void
    {
        $this->settings->set(DemandSettings::CLASSES, 1);
        $this->settings->set(DemandSettings::CLASSES_WAITING, 1);
        $unmet = $this->demandProgram();
        $met = $this->demandProgram();
        $this->filledClass($unmet, 24, 1);
        $this->filledClass($met, 24, 0);
        $title = 'Open night '.$this->ids->next()->value;
        $start = CarbonImmutable::now()->addHours(25)->startOfMinute()->toDateTimeImmutable();
        $this->sessions->event($title, [$this->category], SessionFixture::area($this->ground->area('Area '.$this->unknownId()->value)), $start, ['registration' => SessionRegistration::None, 'description' => 'Come and see the space.']);
        $this->travel(30)->hours();
        $today = $this->app->make(MembershipDays::class)->today();
        $period = ['from' => CarbonImmutable::parse($today)->subDays(2)->format('Y-m-d'), 'to' => $today];
        [, $sees] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::EventsSessionView, Permission::EventsSessionPublisherView, Permission::EventsDemandView]);
        // A role's level of an area gives its lists together; a key is given each permission apart.
        $doesNot = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::EventsSessionView, Permission::EventsSessionPublisherView]);

        $shown = $this->flags($period, $sees);
        $withheld = $this->flags($period, $doesNot);

        $names = [$unmet->name, $met->name, $title];
        $this->assertSame([true, false, null], self::of($shown, $names), 'Its last class began with a place waiting; the other\'s with nobody waiting; an event that is not a class is not marked.');
        $this->assertSame([null, null, null], self::of($withheld, $names), 'A reader who does not see the demand is given no mark.');
    }

    /**
     * A key made through the operation by an admin who holds what it is given and may give it: running
     * reports reads personal data, so the admin may export it.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that names it.
     */
    private function key(array $permissions): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, ...$permissions]);
        $key = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
        ], $admin)->assertStatus(201)->json('key');

        return ['MH-Integration-Key' => (string) $key];
    }

    /**
     * The marks of some sessions, each of which the run gave.
     *
     * @param  array<string, mixed>  $flags  The marks, by title.
     * @param  list<string>  $titles  The sessions' titles.
     * @return list<mixed>
     */
    private static function of(array $flags, array $titles): array
    {
        return array_map(static fn (string $title): mixed => array_key_exists($title, $flags) ? $flags[$title] : 'not given', $titles);
    }

    /**
     * Each session's mark in a run of session activity, by its title.
     *
     * @param  array{from: string, to: string}  $period  The period.
     * @param  array<string, string>  $as  Who runs it.
     * @return array<string, mixed>
     */
    private function flags(array $period, array $as): array
    {
        $response = $this->callOperation('POST', '/api/v1/reports/sessionActivity/runs', $period, $as)->assertStatus(202);
        $this->assertRespondsAsDeclared($response);
        $this->assertSame('done', $response->json('state'));
        $flags = [];
        foreach ((array) $response->json('result.rows') as $row) {
            $cells = array_column((array) $row['cells'], 'value', 'column');
            $flags[(string) $cells['event']] = $cells['unmetDemand'];
        }

        return $flags;
    }
}
