<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Violations;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\ViolationType;
use App\Http\Controllers\Admin\People\ShowPerson;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Steps;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/violations/new`: Record violation, a page that is its form (docs/design.md
 * VIO-2, D317, recordViolation), which the Violations tab of a person's page leads to: under the record head
 * with Back to the person and Record where Save stands, drawn disabled with the kit's sentence for a person who
 * may not record violations. Its fields: the type, of those not retired ({@see ViolationTypeChoices}); when it
 * happened, now to start with; what happened; the words for the person; what follows, which starts as the
 * chosen type's usual consequence where the address names a type, and is otherwise left to the type; where
 * ({@see ViolationPlaces}); the links; and a file, a picture or a PDF, sent after the violation is recorded.
 * The page reads the person, the organization, the types, the areas and the tools together. Drawn after a
 * refusal of Record, it holds what was typed and the key it was sent with.
 */
final readonly class ShowRecordViolation
{
    /** The form's name on its page. */
    public const string FORM = 'recordViolation';

    /** The id of the page's form, which the head's Record sends. */
    public const string FORM_ID = 'recordViolationForm';

    /** The page's title. */
    public const string TITLE = 'Record violation';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first, and whether they may record violations.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  ViolationTypeChoices  $types  The types not retired.
     * @param  ViolationPlaces  $places  The areas and tools of Where.
     * @param  OrganizationTime  $time  The organization's time zone, which the moment is typed in.
     * @param  IdempotencyKeys  $keys  The key Record sends, kept across a refusal.
     * @param  AdminResponses  $pages  The page when the API refuses the person.
     * @param  UrlGenerator  $urls  The person's page, which Back leads to.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private ViolationTypeChoices $types,
        private ViolationPlaces $places,
        private OrganizationTime $time,
        private IdempotencyKeys $keys,
        private AdminResponses $pages,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the type it starts from, the list the person's page was opened from, and what the last sending of the form left.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $this->access->token();
        $asked = $this->pool->readPerson($personId);
        $this->time->ask();
        $this->types->ask();
        $this->places->ask();
        $person = $asked->answer();
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', self::TITLE);
        }
        $types = array_values(array_filter($this->types->types() ?? [], static fn (ViolationType $type): bool => $type->retiredAt === null));
        $startsFrom = FormInput::query($request, 'violationTypeId');
        $type = null;
        foreach ($types as $offered) {
            if ($offered->id === $startsFrom) {
                $type = $offered;
            }
        }
        $fromList = OpenedFrom::keptOrSent($request);

        return new Response($this->views->make('admin.violations.record', [
            'person' => $person,
            'types' => $types,
            'type' => $type,
            'places' => $this->places->options(),
            'now' => $this->time->forField(new \DateTimeImmutable('now')),
            'idempotencyKey' => $this->keys->forForm($request, self::FORM),
            'fromList' => $fromList,
            'steps' => Steps::backAlone($this->urls->route(ShowPerson::ROUTE, ['personId' => $person->id, ...$fromList]), $person->displayName),
            'saveWhyOff' => $this->access->mayCall('recordViolation') ? null : NoPermission::WORDS,
        ])->render());
    }
}
