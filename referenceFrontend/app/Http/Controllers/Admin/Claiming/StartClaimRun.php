<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Claiming;

use App\ApiClient\ApiClient;
use App\ApiClient\ClaimHeldBack;
use App\ApiClient\ClaimInvitationRun;
use App\ApiClient\ClaimRunPeople;
use App\ApiClient\RefusalCode;
use App\ApiClient\StartClaimInvitationRunRequest;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Starts a run of invitations to claim (docs/design.md MIG-4, W-72), by `startClaimInvitationRun`.
 * `POST /admin/claiming/runs` starts a dry run, which counts and sends nothing, and nothing the form
 * sends makes it another: its counts are kept for the run's page, which then offers to send.
 * `POST /admin/claiming/runs/real` sends, and asks a recent reauthentication: where the API asks for one, the
 * person confirms it is them and the run is sent again. Sent, the browser goes to the Claiming page;
 * refused, back to the run's page, in the API's words.
 */
final readonly class StartClaimRun
{
    /** The form's name on the run's page. */
    public const string FORM = 'claimRun';

    /** The name the dry run's counts are kept under for the run's page. */
    public const string KEPT = 'claimRun';

    /** The prefix of a kept count of the people held back for one reason, before the reason. */
    public const string HELD_BACK = 'heldBack.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  AdminFeedback  $feedback  Where the counts are kept.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
        private UrlGenerator $urls,
    ) {}

    /**
     * Count: start a dry run.
     *
     * @param  Request  $request  The form, with `whom`, `most` and its idempotency key.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        return $this->start($request, true);
    }

    /**
     * Send: start the run that sends, offered on the run's page once it has counted.
     *
     * @param  Request  $request  The form, with `whom`, `most` and its idempotency key.
     */
    public function real(Request $request): RedirectResponse
    {
        return $this->start($request, false);
    }

    /**
     * Start a run.
     *
     * @param  Request  $request  The form.
     * @param  bool  $dryRun  Whether it counts only.
     */
    private function start(Request $request, bool $dryRun): RedirectResponse
    {
        $backTo = $this->urls->route('admin.claiming.run');
        $whom = ClaimRunPeople::tryFrom(FormInput::text($request, 'whom'));
        $most = FormInput::wholeNumber($request, 'most', 'Give the most invitations to send as a whole number.');
        if ($whom === null) {
            return $this->back($request, new ShownRefusal(RefusalCode::Malformed->value, 'Choose whom to send to.', ['whom' => 'Choose one.']), $backTo);
        }
        if ($most === null) {
            return $this->back($request, new ShownRefusal(RefusalCode::Malformed->value, 'Give the most invitations to send.', ['most' => 'Give a whole number.']), $backTo);
        }
        if ($most instanceof ShownRefusal) {
            return $this->back($request, $most, $backTo);
        }
        $run = $this->api->startClaimInvitationRun(new StartClaimInvitationRunRequest($whom, $most, $dryRun), FormInput::text($request, IdempotencyKeys::FIELD));
        if (! $run instanceof ClaimInvitationRun) {
            return $this->outcome->refused($request, $run, 'startClaimInvitationRun', self::FORM, $backTo, []);
        }
        if ($run->dryRun) {
            $this->feedback->keep(self::KEPT, self::kept($whom, $most, $run));

            return new RedirectResponse($backTo, 303);
        }

        return $this->outcome->done($request, $this->urls->route('admin.claiming.index'), $run->invited === 1
            ? 'One invitation is on its way.'
            : $run->invited.' invitations are on their way.');
    }

    /**
     * Back to the run's page with a fault of the form found here, before the API is called, and what
     * was typed put back.
     *
     * @param  Request  $request  The form.
     * @param  ShownRefusal  $fault  What is wrong, marking its field.
     * @param  string  $backTo  The run's page.
     */
    private function back(Request $request, ShownRefusal $fault, string $backTo): RedirectResponse
    {
        $this->feedback->refused($fault, self::FORM);
        $request->flashExcept(['_token']);

        return new RedirectResponse($backTo, 303);
    }

    /**
     * What a dry run's page is given: what was asked, and the run's counts, each as text.
     *
     * @param  ClaimRunPeople  $whom  Whom it was asked to send to.
     * @param  int  $most  The most it was asked to send.
     * @param  ClaimInvitationRun  $run  The dry run's answer.
     * @return array<string, string>
     */
    private static function kept(ClaimRunPeople $whom, int $most, ClaimInvitationRun $run): array
    {
        $kept = [
            'whom' => $whom->value,
            'most' => (string) $most,
            'considered' => (string) $run->considered,
            'invited' => (string) $run->invited,
            'leftForLater' => (string) $run->leftForLater,
        ];
        foreach ($run->heldBack as $count) {
            $reason = $count->reason instanceof ClaimHeldBack ? $count->reason->value : $count->reason;
            $kept[self::HELD_BACK.$reason] = (string) $count->count;
        }

        return $kept;
    }
}
