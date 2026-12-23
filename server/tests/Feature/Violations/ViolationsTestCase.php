<?php

declare(strict_types=1);

namespace Tests\Feature\Violations;

use App\Enums\Catalogue\Permission;
use App\Http\Middleware\KeepIdempotency;
use App\Models\Areas\Area;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Models\Violations\Violation;
use App\Models\Violations\ViolationType;
use App\Services\Tools\Tools;
use App\Services\Violations\Violations;
use App\Services\Violations\ViolationTypes;
use App\Support\ActedBy;
use App\Support\Sessions\AreaDetails;
use App\Support\Violations\ViolationPlace;
use App\Support\Violations\ViolationText;
use App\Support\Violations\ViolationTypeFields;
use Carbon\CarbonImmutable;
use Database\Fixtures\AreaFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\People\PeopleOperationsTestCase;

/**
 * The base of the tests of violations (VIO-1 to VIO-12).
 *
 * It gives each test the permissions an admin holds, types and violations made through the part's services, areas and
 * tools for a steward's reach, and the paths.
 */
abstract class ViolationsTestCase extends PeopleOperationsTestCase
{
    /** What an admin who records and reads violations holds, with seeing people. */
    protected const array RECORDER = [Permission::MembersPersonView, Permission::MembersViolationView, Permission::MembersViolationCreate, Permission::MembersViolationEdit, Permission::MembersViolationWithdraw, Permission::MembersViolationTypeView];

    /** What a board member who reviews holds. */
    protected const array BOARD = [...self::RECORDER, Permission::MembersViolationReview];

    /** What an admin who keeps the types holds. */
    protected const array KEEPER = [Permission::MembersViolationTypeView, Permission::MembersViolationTypeCreate, Permission::MembersViolationTypeEdit, Permission::MembersViolationTypeDelete];

    /**
     * Call an operation, a recording by an admin's hand carrying an idempotency key of its own, as a form sends one.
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
        if ($method === 'POST' && preg_match('#^/api/v1/people/[^/]+/violations$#', $uri) === 1 && ! isset($headers[KeepIdempotency::HEADER])) {
            $headers[KeepIdempotency::HEADER] = 'record-'.self::idempotencyKey();
        }

        return parent::callOperation($method, $uri, $body, $headers);
    }

    /**
     * A type made through the part's service, with a name no other test uses.
     *
     * @param  int  $points  Its points.
     * @param  int  $days  Its days.
     * @param  bool  $told  Whether the person is told.
     */
    protected function violationType(int $points = 1, int $days = 365, bool $told = true): ViolationType
    {
        $made = $this->asSomeone(fn (): mixed => $this->app->make(ViolationTypes::class)->create('Type '.$this->ids->next()->value, $points, $days, new ViolationTypeFields(personIsTold: $told, usualConsequence: 'A word with the steward.')));
        $this->assertInstanceOf(ViolationType::class, $made);

        return $made;
    }

    /**
     * A violation recorded through the part's service.
     *
     * @param  Person  $person  Whose it is.
     * @param  ViolationType  $type  Its type.
     * @param  int  $daysAgo  How many days ago it happened.
     * @param  ViolationPlace  $place  Where.
     */
    protected function violationOf(Person $person, ViolationType $type, int $daysAgo = 1, ViolationPlace $place = new ViolationPlace): Violation
    {
        $violations = $this->app->make(Violations::class);

        return $this->asSomeone(fn (): Violation => $violations->record($person, $type, CarbonImmutable::now()->subDays($daysAgo), new ViolationText('Left the lathe running unattended.', 'Please stay with the lathe.'), $place, ActedBy::person($this->admin())));
    }

    /**
     * An area made through the fixture, as its record.
     *
     * @param  ?Area  $inside  The area it sits inside; null for none.
     */
    protected function area(?Area $inside = null): Area
    {
        $fixture = $this->app->make(AreaFixture::class);
        $details = $this->asSomeone(fn (): AreaDetails => $fixture->area('Shop', $inside === null ? null : new AreaDetails($inside->id, $inside->public_id, $inside->name, false, null)));

        return $this->stored(Area::class)->where('public_id', $details->id)->sole();
    }

    /**
     * A tool in an area.
     *
     * @param  Area  $area  The area.
     */
    protected function tool(Area $area): Tool
    {
        return $this->asSomeone(fn (): Tool => $this->app->make(Tools::class)->create('Lathe '.$this->ids->next()->value, $area));
    }

    /**
     * The path of a person's violations.
     *
     * @param  Person|string  $person  The person, or an id in their place.
     */
    protected function violationsOf(Person|string $person): string
    {
        return '/api/v1/people/'.($person instanceof Person ? $person->public_id : $person).'/violations';
    }

    /**
     * The body of a violation recorded through the operation.
     *
     * @param  ViolationType  $type  Its type.
     * @param  array<string, mixed>  $more  More fields.
     * @return array<string, mixed>
     */
    protected function body(ViolationType $type, array $more = []): array
    {
        return ['violationTypeId' => $type->public_id, 'occurredAt' => CarbonImmutable::now()->subHour()->utc()->format('Y-m-d\TH:i:sP'), 'happened' => 'Left the lathe running unattended.', ...$more];
    }
}
