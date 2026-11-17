<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\MethodRequests;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\RecoveryMethodRequestReason;
use App\ApiClient\RecoveryMethodRequestState;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/methodRequests`: the Payment method requests page (docs/design.md PAY-49, MIG-5, PAY-59,
 * listMethodRequests): everyone asked to save a payment method at the payment company now in use, why,
 * when, whether they have saved one since, when a link of it was last opened and when the newest runs
 * out, a page of the API's list at a time. The chips choose those still waiting or those saved, and the
 * filter one reason, the operation's two filters. For a person who may manage requests, each still
 * waiting offers Send a reminder ({@see SendMethodRequestReminder}), and the header Ask people
 * ({@see ShowStartMethodRequests}). It makes one call.
 */
final readonly class ListMethodRequests
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  IdempotencyKeys  $keys  The key each reminder carries.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private IdempotencyKeys $keys,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The form of a request's reminder on the page, as its refusal names it.
     *
     * @param  string  $methodRequestId  The request's id.
     */
    public static function reminderForm(string $methodRequestId): string
    {
        return 'reminder'.$methodRequestId;
    }

    /**
     * The page.
     *
     * @param  Request  $request  The request, with `state`, `reason` and the page's cursor.
     */
    public function __invoke(Request $request): Response
    {
        $state = RecoveryMethodRequestState::tryFrom((string) FormInput::query($request, 'state'));
        $reason = RecoveryMethodRequestReason::tryFrom((string) FormInput::query($request, 'reason'));
        $cursor = FormInput::query($request, 'cursor');
        $requests = $this->api->listMethodRequests($state, $reason, $cursor);
        if ($requests instanceof Refusal) {
            return $this->pages->refusedPage($requests, 'listMethodRequests', 'Payment method requests');
        }
        $mayManage = $this->access->holds(PermissionKey::MoneyRecoveryManage);
        $keys = [];
        if ($mayManage) {
            foreach ($requests->items as $item) {
                $keys[$item->id] = $this->keys->forForm($request, self::reminderForm($item->id));
            }
        }

        return new Response($this->views->make('admin.money.recovery.methodRequests', [
            'requests' => $requests,
            'state' => $state,
            'reason' => $reason,
            'cursor' => $cursor,
            'mayManage' => $mayManage,
            'reminderKeys' => $keys,
        ])->render());
    }
}
