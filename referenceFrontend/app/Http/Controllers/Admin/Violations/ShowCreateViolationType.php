<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Violations;

use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\Steps;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/violation-types/new`: a new violation type's page, which is its form (docs/design.md VIO-1, D317,
 * createViolationType), under the record head with Back alone to the types and Create where Save stands, drawn
 * disabled with the kit's sentence for a person who may not make types: its six fields
 * (admin.violations.typeFields), Points starting at 1, Counts for at 365 days and Tell the person ticked. It
 * reads nothing. Drawn after a refusal of Create, it holds what was typed and the key it was sent with.
 */
final readonly class ShowCreateViolationType
{
    /** The form's name on its page. */
    public const string FORM = 'createViolationType';

    /** The id of the page's form, which the head's Create sends. */
    public const string FORM_ID = 'newViolationTypeForm';

    /**
     * @param  CurrentPerson  $access  Whether the person may make types.
     * @param  IdempotencyKeys  $keys  The key Create sends, kept across a refusal.
     * @param  UrlGenerator  $urls  The types, which Back leads to.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     */
    public function __invoke(Request $request): Response
    {
        $this->access->token();

        return new Response($this->views->make('admin.violations.typeCreate', [
            'steps' => Steps::backAlone($this->urls->route(ViolationTypeList::ROUTE), ListViolationTypes::TITLE),
            'idempotencyKey' => $this->keys->forForm($request, self::FORM),
            'saveWhyOff' => $this->access->mayCall('createViolationType') ? null : NoPermission::WORDS,
        ])->render());
    }
}
