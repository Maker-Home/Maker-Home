<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reimbursements;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AccountingPlugin;
use App\Services\Admin\AdminResponses;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\MoneyAmount;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/reimbursements/{reimbursementRequestId}/approve`, `/decline` and `/void`: the form of the
 * treasurer's answer to a reimbursement request (docs/design.md PAY-76, PAY-77), offered to a person who may give
 * that answer, each a page of its own that a modal shows, opened from the page Reimbursements or, for a request
 * that names a class, from the page Instructor pay: it is the one act on the one request either way. Each shows
 * the request as the server answers it: its person, its class where it names one, the amount, what it was for, the
 * way and its receipt. Approve asks the amount, prefilled with what was asked, the way, prefilled with the
 * person's, a reason, needed where the amount is changed, and, where an accounting plugin is on, the
 * receipt's expense account, drawn disabled for a person who may not read the plugin's lists, picked from the plugin's list of expense accounts
 * (PAY-15, {@see AccountingPlugin}) ({@see ApproveReimbursement}); Decline asks the
 * reason the person is told ({@see DeclineReimbursement}); Void asks the reason of the void
 * ({@see VoidReimbursement}). Each goes back to the tab of the page it was opened from ({@see self::tab()}):
 * Approve and Decline to Waiting, Void to All on Reimbursements or to Approved on Instructor pay. It reads the
 * request once.
 */
final readonly class ShowReimbursementAnswer
{
    /** Each answer's form name, operation, the tab of each page it goes back to and its title, by the answer. */
    public const array ANSWERS = [
        'approve' => ['form' => 'approveReimbursement', 'operation' => 'approveReimbursementRequest', 'tab' => 'admin.reimbursements.index', 'instructorPayTab' => 'admin.instructorPay.index', 'title' => 'Approve the reimbursement for'],
        'decline' => ['form' => 'declineReimbursement', 'operation' => 'declineReimbursementRequest', 'tab' => 'admin.reimbursements.index', 'instructorPayTab' => 'admin.instructorPay.index', 'title' => 'Decline the reimbursement for'],
        'void' => ['form' => 'voidReimbursement', 'operation' => 'voidReimbursementRequest', 'tab' => 'admin.reimbursements.all', 'instructorPayTab' => 'admin.instructorPay.approved', 'title' => 'Void the reimbursement for'],
    ];

    /**
     * The route of the tab an answer goes back to: of the page Instructor pay where its form was opened from
     * there, and of the page Reimbursements otherwise.
     *
     * @param  'approve'|'decline'|'void'  $answer  The answer.
     * @param  Request  $request  The request, which says where the form was opened from.
     */
    public static function tab(string $answer, Request $request): string
    {
        return self::ANSWERS[$answer][ReimbursementsTabs::fromInstructorPay($request) ? 'instructorPayTab' : 'tab'];
    }

    /**
     * The parameters of an answer's form's address: the request, and where it was opened from where that is
     * the page Instructor pay.
     *
     * @param  string  $reimbursementRequestId  The request.
     * @param  Request  $request  The request, which says where the form was opened from.
     * @return array<string, string>
     */
    public static function formParameters(string $reimbursementRequestId, Request $request): array
    {
        return ['reimbursementRequestId' => $reimbursementRequestId, ...(ReimbursementsTabs::fromInstructorPay($request) ? [ReimbursementsTabs::FROM => ReimbursementsTabs::FROM_INSTRUCTOR_PAY] : [])];
    }

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  IdempotencyKeys  $keys  The key the form carries.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  UrlGenerator  $urls  Where the form goes, and the tab it goes back to.
     * @param  AccountingPlugin  $books  The accounting plugin, whose expense accounts Approve picks from.
     */
    public function __construct(
        private ApiPool $pool,
        private IdempotencyKeys $keys,
        private AdminResponses $pages,
        private Factory $views,
        private UrlGenerator $urls,
        private AccountingPlugin $books,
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
        $unopened = $this->pages->unlessRoleGrants($declared['operation'], ReimbursementsTabs::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        if ($answer === 'approve') {
            $this->books->ask();
        }
        $asked = $this->pool->readReimbursementRequest($reimbursementRequestId)->answer();
        if ($asked instanceof Refusal) {
            return $this->pages->refusedPage($asked, 'readReimbursementRequest', ReimbursementsTabs::TITLE);
        }

        $data = [
            'asked' => $asked,
            'form' => $declared['form'],
            'title' => $declared['title'].' '.$asked->person->name,
            'typedAmount' => MoneyAmount::typed($asked->amount->amount, $asked->amount->currency),
            'back' => $this->urls->route(self::tab($answer, $request)),
            'from' => ReimbursementsTabs::fromInstructorPay($request) ? [ReimbursementsTabs::FROM => ReimbursementsTabs::FROM_INSTRUCTOR_PAY] : [],
            'fromInstructorPay' => ReimbursementsTabs::fromInstructorPay($request),
            'idempotencyKey' => $this->keys->forForm($request, $declared['form']),
            'expensePluginId' => $answer === 'approve' ? $this->books->plugin()?->id : null,
        ];

        return new Response(match ($answer) {
            'approve' => $this->views->make('admin.reimbursements.approve', $data)->render(),
            'decline' => $this->views->make('admin.reimbursements.decline', $data)->render(),
            default => $this->views->make('admin.reimbursements.void', $data)->render(),
        });
    }
}
