<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Violations;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\Lists\Steps;
use App\Support\Admin\RecordTags;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/violation-types/{violationTypeId}`: one violation type's page, which is its form (docs/design.md
 * VIO-1, D317, readViolationType), under its head with Back alone to the types, since the API gives no
 * neighbors of a type, and its status, Offered or Retired. Its one section holds the type's six fields, open
 * and filled in, which the head's Save sends ({@see ChangeViolationType}); for a person who may not change types
 * every field and Save are drawn disabled with the kit's sentence. A retired type's fields are read-only and it
 * has no Save. Drawn after a refusal of Save, the form holds what was typed and the tag it was sent with.
 */
final readonly class ShowViolationType
{
    /** The form's name, as its refusal names it. */
    public const string FORM = 'changeViolationType';

    /** The id of the page's form, which the head's Save sends. */
    public const string FORM_ID = 'violationTypeForm';

    /** The part that holds the form. */
    public const string FORM_PART = 'violationTypeDetails';

    /** The parts Save and Discard redraw: the head and the part that holds the form. */
    public const string DETAILS = 'violationTypeHead '.self::FORM_PART;

    /**
     * @param  CurrentPerson  $access  Who is calling, read first, and whether they may change types.
     * @param  ApiPool  $pool  The page's reads sent together.
     * @param  OrganizationTime  $time  The organization, read with the type for the page's frame.
     * @param  AdminResponses  $pages  The page when the API refuses the type.
     * @param  UrlGenerator  $urls  The types, which Back leads to.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private OrganizationTime $time,
        private AdminResponses $pages,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $violationTypeId  The type's id, from the path.
     */
    public function __invoke(Request $request, string $violationTypeId): Response
    {
        $this->access->token();
        $asked = $this->pool->readViolationType($violationTypeId);
        $this->time->ask();
        $type = $asked->answer();
        if ($type instanceof Refusal) {
            return $this->pages->refusedPage($type, 'readViolationType', 'Violation type');
        }

        return new Response($this->views->make('admin.violations.typeShow', [
            'type' => $type,
            'steps' => Steps::backAlone($this->urls->route(ViolationTypeList::ROUTE), ListViolationTypes::TITLE),
            'etag' => RecordTags::forForm($request, self::FORM, $type->etag),
            'saveWhyOff' => $this->access->mayCall('changeViolationType') ? null : NoPermission::WORDS,
        ])->render());
    }
}
