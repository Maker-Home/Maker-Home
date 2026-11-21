<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Money;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\InstructorPay\ShowQuestionedEarnings;
use Dom\HTMLDocument;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The Questions tab of the treasurer's page of instructor pay (docs/design.md INS-7), with the client
 * faked: the questioned lines with each column; Answer's form, the answer sent and the row leaving in
 * place; a refusal of Answer drawn in its form; a question answered already drawn with no form, and
 * with no refusal after an Answer sent again; Answer
 * disabled with the kit's sentence for a person who may not manage instructor pay; the badge Question on
 * the Waiting and Approved tabs; and the queue's item of a questioned line, its words and where it leads.
 */
final class InstructorPayQuestionsTest extends AdminScreenTestCase
{
    /** The version tag a form sends back, as the record's read answers it. */
    private const string TAG = '"r0000000000000000000000000000a5a5"';

    /** The treasurer's permissions for instructor pay. */
    private const array TREASURER = ['money.instructorPay.view', 'money.instructorPay.manage'];

    /** The list's path on the API. */
    private const string LIST = '/api/v1/instructorEarnings';

    /** The tab. */
    private const string TAB = '/admin/instructorPay/questions';

    /**
     * A line as the API answers it, with an open question.
     *
     * @param  string  $word  The word its id is made from.
     * @param  array<string, mixed>  $fields  Fields that differ.
     * @return array<string, mixed>
     */
    private static function line(string $word, array $fields = []): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"rc9cef13e36a3b5af8a21193f443dec54"',
            'instructor' => ['id' => A::id('instructor'), 'etag' => '"r912dc841ac558778e3605dad00ad75fe"', 'name' => 'Sample Instructor'],
            'event' => ['id' => A::id('laser'), 'etag' => '"r6ebf602fee509aafa49ffbb92bd0537f"', 'title' => 'Laser cutter basics'],
            'type' => 'pay',
            'amount' => ['amount' => 5000, 'currency' => 'USD'],
            'corrects' => null,
            'reason' => null,
            'facts' => null,
            'status' => 'approved',
            'payment' => null,
            'question' => ['note' => 'Was the second meeting counted?', 'askedAt' => A::MOMENT, 'answer' => null, 'answeredAt' => null, 'answeredBy' => null, 'answeredByIntegrationKeyId' => null],
            ...$fields,
        ];
    }

    /**
     * The address of Answer for a line of the class.
     *
     * @param  string  $word  The word the line's id is made from.
     */
    private static function form(string $word): string
    {
        return '/admin/instructorPay/classes/'.A::id('laser').'/earnings/'.A::id($word).'/answer';
    }

    /**
     * The element of a page with an id, whole.
     *
     * @param  string  $html  The page.
     * @param  string  $id  The id.
     */
    private static function row(string $html, string $id): string
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $element = $document->getElementById($id);
        self::assertNotNull($element, 'The page draws '.$id.'.');

        return $document->saveHtml($element);
    }

    public function test_the_tab_lists_each_questioned_line_with_its_instructor_class_amount_status_and_question(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', self::LIST, 200, A::list([self::line('asked'), self::line('waits', ['status' => 'waiting', 'amount' => ['amount' => -1500, 'currency' => 'USD']])], 'nextQuestions'));

        $page = $this->get(self::TAB);

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Waiting', 'Approved', 'Paid', 'Questions']);
        $page->assertSeeInOrder(['Instructor', 'Class', 'Amount', 'Status', 'Question',
            'Sample Instructor', 'Laser cutter basics', '$50.00', 'Approved', 'Was the second meeting counted?', 'Asked 15 Jan 2030, 09:30 UTC',
            'Sample Instructor', 'Laser cutter basics', '-$15.00', 'Waiting']);
        $this->assertContains($this->api->callsTo('GET', self::LIST)[0]['query']['questioned'], ['true', true, '1']);
        $page->assertSee('id="earning-'.A::id('asked').'"', false);
        $page->assertSee('href="http://localhost'.self::form('asked').'" data-mh-modal="" data-mh-target="'.ShowQuestionedEarnings::LIST.'"', false);
        $page->assertSee('href="http://localhost/admin/instructorPay/questions?cursor=nextQuestions" rel="next" data-testid="nextPage" data-mh-target="'.ShowQuestionedEarnings::LIST.'"', false);
    }

    public function test_answer_shows_the_question_sends_the_answer_and_the_row_leaves_the_tab_in_place(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', self::LIST, 200, A::list([self::line('asked'), self::line('other', ['instructor' => ['id' => A::id('second'), 'etag' => '"r2458f93e48f19ee10f5999feab6c6c9a"', 'name' => 'Second Instructor'], 'question' => null])]));

        $shown = $this->get(self::form('asked').'?cursor=pageTwo');
        $shown->assertOk()->assertSeeInOrder(['Answer Sample Instructor', 'Laser cutter basics', '$50.00', 'Approved', 'Was the second meeting counted?', 'Answer', 'Send']);
        $shown->assertSee('<input type="hidden" name="_method" value="PUT">', false)->assertSee('<input type="hidden" name="cursor" value="pageTwo">', false);
        $this->assertSame(['eventId' => A::id('laser'), 'limit' => '200'], $this->api->callsTo('GET', self::LIST)[0]['query']);

        $path = '/api/v1/instructorEarnings/'.A::id('asked').'/question/answer';
        $this->api->answer('PUT', $path, 200, self::line('asked', ['question' => ['note' => 'Was the second meeting counted?', 'askedAt' => A::MOMENT, 'answer' => 'Yes.', 'answeredAt' => A::MOMENT, 'answeredBy' => null, 'answeredByIntegrationKeyId' => null]]));
        $this->call('PUT', self::form('asked'), ['etag' => self::TAG, 'note' => ' Yes, both are in it. ', 'cursor' => 'pageTwo'], [], [], InPlace::fromModal(url(self::TAB.'?cursor=pageTwo')))
            ->assertNoContent()->assertHeader('MH-Go', url(self::TAB.'?cursor=pageTwo'));
        $this->assertSame(['note' => 'Yes, both are in it.'], $this->api->callsTo('PUT', $path)[0]['body']);

        $this->api->forgetAnswers();
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', self::LIST, 200, A::list([]));
        $html = (string) $this->get(self::TAB.'?cursor=pageTwo', InPlace::read(ShowQuestionedEarnings::LIST))->assertOk()->getContent();
        $part = InPlace::part($html, ShowQuestionedEarnings::LIST);
        $this->assertStringContainsString('No question waits for an answer.', $part);
        $this->assertStringNotContainsString('data-testid="questionRow"', $part);
        $this->assertMatchesRegularExpression('/data-mh-notice[^>]*>\s*Your answer to Sample Instructor is sent\./', $html);
    }

    public function test_a_refusal_of_answer_is_drawn_in_its_form_and_an_empty_answer_is_not_sent(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', self::LIST, 200, A::list([self::line('asked')]));
        $path = '/api/v1/instructorEarnings/'.A::id('asked').'/question/answer';
        $this->api->answer('PUT', $path, 400, A::refusal('malformed', 'Some of what was sent is not right.', ['note' => 'Keep the answer under 2,000 characters.']));

        $this->from(self::form('asked'))->put(self::form('asked'), ['etag' => self::TAG, 'note' => 'Too long'])->assertRedirect(self::form('asked'));
        $this->get(self::form('asked'))->assertSee('Keep the answer under 2,000 characters.')->assertSee('Too long')->assertDontSee('A developer\'s message the page never shows.');

        $this->from(self::form('asked'))->put(self::form('asked'), ['etag' => self::TAG, 'note' => ''])->assertRedirect(self::form('asked'));
        $this->get(self::form('asked'))->assertSee('Write the answer.');
        $this->assertCount(1, $this->api->callsTo('PUT', $path));
    }

    public function test_a_question_answered_already_opened_by_its_address_shows_its_answer_and_no_form(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', self::LIST, 200, A::list([self::line('asked', ['question' => ['note' => 'Was it counted?', 'askedAt' => A::MOMENT, 'answer' => 'Yes, it was.', 'answeredAt' => A::MOMENT, 'answeredBy' => null, 'answeredByIntegrationKeyId' => null]])]));

        $this->get(self::form('asked'))->assertOk()->assertSee('This question is answered already.')->assertSee('Yes, it was.')->assertDontSee('data-testid="answerQuestionForm"', false);
    }

    public function test_an_answer_sent_again_says_only_that_the_question_is_answered_already(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('PUT', '/api/v1/instructorEarnings/'.A::id('asked').'/question/answer', 404, A::refusal('notFound', 'That was not found.'));
        $this->from(self::form('asked'))->put(self::form('asked'), ['etag' => self::TAG, 'note' => 'Yes, it was.'])->assertRedirect(self::form('asked'));

        $this->api->answer('GET', self::LIST, 200, A::list([self::line('asked', ['question' => ['note' => 'Was it counted?', 'askedAt' => A::MOMENT, 'answer' => 'Yes, it was.', 'answeredAt' => A::MOMENT, 'answeredBy' => null, 'answeredByIntegrationKeyId' => null]])]));
        $page = $this->get(self::form('asked'));

        $page->assertOk()->assertSee('This question is answered already.')->assertDontSee('That was not found.')->assertDontSee('data-testid="refusal"', false);
    }

    public function test_answer_is_drawn_disabled_with_the_kits_sentence_without_the_permission_to_manage(): void
    {
        $this->signInHolding(['money.instructorPay.view']);
        $this->api->answer('GET', self::LIST, 200, A::list([self::line('asked')]));

        $html = (string) $this->get(self::TAB)->assertOk()->getContent();

        InPlace::assertDisabledIn(InPlace::part($html, ShowQuestionedEarnings::LIST), 'answer');
        $this->assertStringNotContainsString('/answer"', $html);
        $this->get(self::form('asked'))->assertSee('You do not have permission to do that.')->assertDontSee('data-testid="answerQuestionForm"', false);
        $this->assertControlsDisabledNotLeftOut(self::TAB, [PermissionKey::MoneyInstructorPayView], function (): void {
            $this->api->answer('GET', self::LIST, 200, A::list([self::line('asked')]));
        });
    }

    public function test_a_line_with_an_open_question_carries_the_badge_on_the_waiting_and_the_approved_tabs(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', self::LIST, 200, A::list([self::line('asked', ['status' => 'waiting']), self::line('plain', ['status' => 'waiting', 'question' => null])]));
        $this->api->answer('GET', '/api/v1/instructorPaymentsDue', 200, ['items' => [[
            'etag' => '"r324e961cf58a8dd079edcf5d6860fe5e"',
            'instructor' => ['id' => A::id('instructor'), 'etag' => '"r912dc841ac558778e3605dad00ad75fe"', 'name' => 'Sample Instructor'], 'amount' => ['amount' => 10000, 'currency' => 'USD'], 'payable' => true,
            'earnings' => [self::line('owed'), self::line('answered', ['question' => ['note' => 'Was it counted?', 'askedAt' => A::MOMENT, 'answer' => 'Yes.', 'answeredAt' => A::MOMENT, 'answeredBy' => null, 'answeredByIntegrationKeyId' => null]])],
        ]]]);

        $waiting = (string) $this->get('/admin/instructorPay')->assertOk()->getContent();
        $approved = (string) $this->get('/admin/instructorPay/approved')->assertOk()->getContent();

        foreach ([[$waiting, 'asked', 'plain'], [$approved, 'owed', 'answered']] as [$html, $with, $without]) {
            $this->assertStringContainsString('data-testid="questionBadge">Question</span>', self::row($html, 'earning-'.A::id($with)));
            $this->assertStringNotContainsString('questionBadge', self::row($html, 'earning-'.A::id($without)));
        }
    }

    public function test_the_queue_item_of_a_questioned_line_says_so_and_leads_to_its_row_of_the_questions_tab(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', '/api/v1/queues/instructorPay/items', 200, A::list([[
            'id' => A::id('item'),
            'etag' => '"r83632acbc33fc0a161873ff7ec652a85"', 'queueKey' => 'instructorPay', 'record' => ['type' => 'instructorEarning', 'id' => A::id('asked'), 'etag' => '"r93b569260c5a5f084dc3b731fc8bb371"'],
            'person' => A::personSummary('instructor', 'Sample Instructor'), 'since' => A::MOMENT, 'takenBy' => null, 'takenAt' => null, 'notes' => [],
            'securityEvent' => null, 'pluginId' => null, 'staleBackup' => null, 'held' => null, 'teachingOffer' => null, 'instructorApplication' => null, 'refundNotMade' => null,
            'instructorEarning' => ['eventId' => A::id('laser'), 'eventTitle' => 'Laser cutter basics', 'amount' => ['amount' => 5000, 'currency' => 'USD'], 'status' => 'paid', 'questioned' => true],
            'eventListing' => null, 'sourceRoll' => null,
        ]]));

        $page = $this->get('/admin/queues/instructorPay');

        $page->assertSee('Sample Instructor: $50.00 for Laser cutter basics, paid, with a question');
        $page->assertSee('href="http://localhost/admin/instructorPay/questions#earning-'.A::id('asked').'" data-testid="itemLeadsTo">The question</a>', false);
    }
}
