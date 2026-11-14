<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/plans`: make a plan (docs/design.md MEM-3, createPlan), with its price, term, people
 * covered, grace period, and whether it needs approval, may be paused and can be bought by the public.
 * The form carries the idempotency key its page drew, so a second press, or a press again after an
 * answer whose outcome is not known, makes no second plan (API-4, R64).
 */
final readonly class CreatePlan
{
    /** The form's name on its page. */
    public const string FORM = 'plan';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The plan's page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $backTo = $this->urls->route('admin.plans.create');
        $plan = (new PlanInput($request))->toCreate();
        $made = $plan instanceof Refusal ? $plan : $this->api->createPlan($plan, FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'createPlan', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('admin.plans.show', ['planId' => $made->id]), 'The plan was made.');
    }
}
