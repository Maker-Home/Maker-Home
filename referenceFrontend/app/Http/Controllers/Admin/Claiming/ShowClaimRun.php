<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Claiming;

use App\ApiClient\ClaimHeldBack;
use App\ApiClient\ClaimRunPeople;
use App\Services\Admin\AdminFeedback;
use App\Support\Admin\ClaimWords;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/claiming/run`: the page of a run of invitations to claim (docs/design.md MIG-4, W-72). It
 * first asks whom to send to and the most to send, and counts: a dry run, which sends nothing. Once a
 * dry run has counted, the page says how many it would send, leave for later and hold back, and why,
 * and offers to send them, which asks the person to confirm it is them. The Claiming page opens it in a
 * modal, and it is a page of its own with script off. It calls no operation when it opens.
 */
final readonly class ShowClaimRun
{
    /** The most a new run's form offers to send. */
    public const int SUGGESTED_MOST = 100;

    /**
     * @param  AdminFeedback  $feedback  The dry run's counts, kept for this page.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private AdminFeedback $feedback,
        private IdempotencyKeys $keys,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request.
     */
    public function __invoke(Request $request): Response
    {
        $kept = $this->feedback->kept(StartClaimRun::KEPT);
        $counted = $kept === null ? null : self::counted($kept);
        $oldWhom = $request->old('whom');
        $oldMost = $request->old('most');

        return new Response($this->views->make('admin.claiming.run', [
            'choices' => array_map(static fn (ClaimRunPeople $whom): array => ['value' => $whom->value, 'label' => ClaimWords::whom($whom)], ClaimRunPeople::cases()),
            'whom' => $counted['whom'] ?? (is_string($oldWhom) ? $oldWhom : ClaimRunPeople::Either->value),
            'most' => $counted['most'] ?? (is_string($oldMost) ? $oldMost : (string) self::SUGGESTED_MOST),
            'counted' => $counted,
            'idempotencyKey' => $this->keys->forForm($request, StartClaimRun::FORM),
        ])->render());
    }

    /**
     * What the page draws of a dry run: what was asked, the counts, and each reason people were held
     * back with how many, in words.
     *
     * @param  array<string, string|null>  $kept  What the dry run kept.
     * @return array{whom: string, most: string, sentTo: string, considered: int, invited: int, leftForLater: int, heldBack: list<array{reason: string, count: int}>}
     */
    private static function counted(array $kept): array
    {
        $whom = ClaimRunPeople::tryFrom($kept['whom'] ?? '') ?? ClaimRunPeople::Either;
        $heldBack = [];
        foreach ($kept as $field => $value) {
            if (str_starts_with($field, StartClaimRun::HELD_BACK)) {
                $reason = substr($field, strlen(StartClaimRun::HELD_BACK));
                $heldBack[] = ['reason' => ClaimWords::heldBack(ClaimHeldBack::tryFrom($reason) ?? $reason), 'count' => (int) $value];
            }
        }

        return [
            'whom' => $whom->value,
            'most' => (string) ($kept['most'] ?? self::SUGGESTED_MOST),
            'sentTo' => ClaimWords::sentTo($whom),
            'considered' => (int) ($kept['considered'] ?? 0),
            'invited' => (int) ($kept['invited'] ?? 0),
            'leftForLater' => (int) ($kept['leftForLater'] ?? 0),
            'heldBack' => $heldBack,
        ];
    }
}
