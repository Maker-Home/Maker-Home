<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\MoneyAmount;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/instructorPay/reimbursements/{reimbursementRequestId}/approve`, `/decline` and `/void`: the form of
 * the treasurer's answer to a reimbursement request (docs/design.md INS-10, INS-11), offered to a person who may
 * give that answer, each a page of its own that a modal shows. Each shows the request as the server answers it:
 * its instructor, class, amount, what it was for and its receipt. Approve asks the amount, prefilled with what
 * was asked, and a reason, needed where the amount is changed ({@see ApproveReimbursement}); Decline asks the
 * reason the instructor is told ({@see DeclineReimbursement}); Void asks the reason of the void
 * ({@see VoidReimbursement}). Approve and Decline go back to the Waiting tab, Void to the Approved tab. It reads
 * the request once.
 */
final readonly class ShowReimbursementAnswer
{
    /** Each answer's form name, operation, the tab it goes back to and its title, by the answer. */
    public const array ANSWERS = [
        'approve' => ['form' => 'approveReimbursement', 'operation' => 'approveReimbursementRequest', 'tab' => 'admin.instructorPay.index', 'title' => 'Approve the reimbursement for'],
        'decline' => ['form' => 'declineReimbursement', 'operation' => 'declineReimbursementRequest', 'tab' => 'admin.instructorPay.index', 'title' => 'Decline the reimbursement for'],
        'void' => ['form' => 'voidReimbursement', 'operation' => 'voidReimbursementRequest', 'tab' => 'admin.instructorPay.approved', 'title' => 'Void the reimbursement for'],
    ];

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  IdempotencyKeys  $keys  The key the form carries.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  UrlGenerator  $urls  Where the form goes, and the tab it goes back to.
     */
    public function __construct(
        private ApiPool $pool,
        private IdempotencyKeys $keys,
        private AdminAnswers $pages,
        private Factory $views,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request.
     * @param  string  $reimbursementRequestId  The request, from the path.
     * @param  string  $answer  Which answer: approve, decline or void, as the route names it.
     *
     * @throws NotFoundHttpException For an answer that is none of the three.
     */
    public function __invoke(Request $request, string $reimbursementRequestId, string $answer): Response
    {
        $declared = self::ANSWERS[$answer] ?? throw new NotFoundHttpException('No such answer.');
        $unopened = $this->pages->unlessRoleGives($declared['operation'], InstructorPayTabs::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $asked = $this->pool->readReimbursementRequest($reimbursementRequestId)->answer();
        if ($asked instanceof Refusal) {
            return $this->pages->refusedPage($asked, 'readReimbursementRequest', InstructorPayTabs::TITLE);
        }

        $data = [
            'asked' => $asked,
            'form' => $declared['form'],
            'title' => $declared['title'].' '.$asked->instructor->name,
            'typedAmount' => MoneyAmount::typed($asked->amount->amount, $asked->amount->currency),
            'back' => $this->urls->route($declared['tab']),
            'idempotencyKey' => $this->keys->forForm($request, $declared['form']),
        ];

        return new Response(match ($answer) {
            'approve' => $this->views->make('admin.instructorPay.reimbursementApprove', $data)->render(),
            'decline' => $this->views->make('admin.instructorPay.reimbursementDecline', $data)->render(),
            default => $this->views->make('admin.instructorPay.reimbursementVoid', $data)->render(),
        });
    }
}
