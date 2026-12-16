<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Violations;

use App\ApiClient\ApiClient;
use App\ApiClient\CreateViolationTypeRequest;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RespondsWith;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/violation-types`: create a violation type (docs/design.md VIO-1, createViolationType), the Create
 * of the new type's page ({@see ShowCreateViolationType}), sent as a page with the idempotency key the page
 * drew: on to the new type's page; a refusal, a name taken already among them, goes back to the new type's page
 * in the API's words, with what was typed. A person who may not make types is refused before anything is sent.
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class CreateViolationType
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The form and the type's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  CurrentPerson  $access  Whether the person is known not to be allowed the press.
     * @param  IdempotencyKeys  $keys  A fresh key, where the form sent none.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private CurrentPerson $access,
        private IdempotencyKeys $keys,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with the type's six fields and the idempotency key.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $backTo = $this->urls->route('admin.violationTypes.create');
        if ($this->access->knownNotPermitted('createViolationType')) {
            return $this->outcome->notPermitted($request, ShowCreateViolationType::FORM, $backTo);
        }
        $typed = ViolationTypeInput::from($request);
        if ($typed instanceof ShownRefusal) {
            return $this->outcome->refusedShown($request, $typed, ShowCreateViolationType::FORM, $backTo);
        }
        $key = FormInput::filled($request, IdempotencyKeys::FIELD) ?? $this->keys->forForm($request, ShowCreateViolationType::FORM);
        $made = $this->api->createViolationType(new CreateViolationTypeRequest(
            $typed->name,
            $typed->points,
            $typed->countsForDays,
            $typed->description,
            $typed->personIsTold,
            $typed->usualConsequence,
        ), $key);
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'createViolationType', ShowCreateViolationType::FORM, $backTo);
        }

        return $this->outcome->to($this->urls->route('admin.violationTypes.show', ['violationTypeId' => $made->id]));
    }
}
