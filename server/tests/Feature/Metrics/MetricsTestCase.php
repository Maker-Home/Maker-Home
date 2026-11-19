<?php

declare(strict_types=1);

namespace Tests\Feature\Metrics;

use App\Contracts\Metrics\MetricSource;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Metrics\ListMetricsRequest;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\Metrics\MetricSources;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\HoldingLimitRecords;
use App\Support\Permissions\RoleDefinition;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Reports\ReportsTestCase;

/**
 * The base of the metrics' tests, on the reports part's base: real callers, the real permission function
 * and the real memberships. A test adds a source of its own under keys of its own.
 */
abstract class MetricsTestCase extends ReportsTestCase
{
    /**
     * Add a source to the catalogue of metrics.
     *
     * @param  MetricSource  $source  The source.
     */
    protected function addSource(MetricSource $source): void
    {
        $this->app->make(MetricSources::class)->add(static fn (): MetricSource => $source);
    }

    /**
     * Give a person a permission through a role limited to one mailing list, as the messages part would
     * say the list is on file.
     *
     * @param  Person  $person  The person.
     * @param  list<Permission>  $permissions  What the role gives, each at its level.
     */
    protected function giveLimited(Person $person, array $permissions): void
    {
        $listId = $this->ids->next()->value;
        $records = new HoldingLimitRecords;
        $records->add(HoldingLimitType::MailingList, static fn (string $recordId): bool => $recordId === $listId);
        $this->app->instance(HoldingLimitRecords::class, $records);
        $this->app->forgetInstance(RoleGrantService::class);
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = Level::None;
        }
        foreach ($permissions as $permission) {
            $level = $permission->level();
            if ($level !== null && ! $levels[$permission->area()->value]->includes($level)) {
                $levels[$permission->area()->value] = $level;
            }
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Role '.$this->ids->next()->value, new AreaLevels($levels), []));
        $grant = $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system(), new HoldingLimit(HoldingLimitType::MailingList, $listId));
        $this->assertInstanceOf(RoleGrant::class, $grant);
    }

    /**
     * Every metric the list gives a caller, page after page, by key.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $query  More of the query, such as `&key=one`.
     * @return array<string, array<string, mixed>>
     */
    protected function metricsOf(array $as, string $query = ''): array
    {
        $metrics = [];
        $cursor = null;
        do {
            $response = $this->callOperation('GET', '/api/v1/metrics?limit=200'.$query.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as);
            $response->assertStatus(200);
            $this->assertAnswersAsDeclared($response);
            foreach ((array) $response->json('items') as $item) {
                $item = (array) $item;
                $metrics[(string) $item['key']] = $item;
            }
            $cursor = $response->json('nextCursor');
        } while (is_string($cursor));

        return $metrics;
    }

    /**
     * Call an operation, as the base class does, forgetting the list's form request after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        $this->app->forgetInstance(ListMetricsRequest::class);

        return $response;
    }
}
