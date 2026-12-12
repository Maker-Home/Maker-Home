<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use Tests\Feature\Admin\Events\EventsScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\ClassReviewAnswers as R;
use Tests\Support\InPlace;

/**
 * The admin's Class reviews (docs/design.md EVT-47, ADM-1), with the client faked: the list draws each
 * review with when it was answered, its class, its course, who wrote it, its status and whether it may be
 * quoted, the menu offering it in Events and drawing it disabled without the permission; its filters are
 * asked of the API, Pictures to approve among them; a row opens the review to read, every answer with it; and
 * the review's pictures are approved from the picture's tag and deleted in place, each drawn disabled without its
 * permission.
 */
final class ClassReviewsScreensTest extends EventsScreenTestCase
{
    public function test_the_list_draws_each_review_and_the_menu_offers_it(): void
    {
        $this->holding(PermissionKey::EventsClassReviewView, PermissionKey::MembersPersonView);
        $this->api->respond('GET', '/api/v1/classReviews', 200, A::list([R::answered(), R::review(['id' => A::id('openReview'), 'person' => A::personSummary('other', 'Other Reviewer')])]));

        $page = $this->get('/admin/classReviews');

        self::assertAdminPage($page);
        self::assertMenuEntryIn($page, 'Class reviews', 'Events');
        $page->assertSeeInOrder(['Answered', 'Class', 'Course', 'Written by', 'Status', 'May be quoted'])
            ->assertSeeInOrder(['Laser basics', 'Sample Reviewer', 'Answered', 'Yes', 'Not answered', 'Other Reviewer', 'Open'], false);
        $page->assertSee('href="http://localhost/admin/classReviews/'.R::REVIEW.'" data-mh-modal="" data-mh-page="" data-testid="classReviewLink"', false);
        $page->assertSee('href="http://localhost/admin/people/'.A::id('reviewer').'"', false);
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="classReviewRow"'));
    }

    public function test_the_filters_are_asked_of_the_api(): void
    {
        $this->holding(PermissionKey::EventsClassReviewView);
        $this->api->respond('GET', '/api/v1/classReviews', 200, A::list([]));

        $page = $this->get('/admin/classReviews?state=answered&quotable=yes')->assertOk();

        $this->assertSame(['state' => 'answered', 'quotable' => 'true', 'limit' => '50', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/classReviews')[0]['query']);
        $page->assertSee('name="state"', false)->assertSee('name="quotable"', false)->assertSee('data-testid="noClassReviews"', false);
    }

    public function test_the_menu_draws_class_reviews_disabled_without_the_permission(): void
    {
        $this->holding(PermissionKey::EventsRegistrationBlockView);
        $this->api->respond('GET', '/api/v1/registrationBlocks', 200, A::list([]));

        self::assertMenuDisables($this->get('/admin/noShows')->assertOk(), 'Class reviews');
    }

    public function test_a_row_opens_the_review_with_every_answer(): void
    {
        $this->holding(PermissionKey::EventsClassReviewView, PermissionKey::MembersPersonView);
        $this->api->respond('GET', '/api/v1/classReviews/'.R::REVIEW, 200, R::answered());

        $page = $this->get('/admin/classReviews/'.R::REVIEW)->assertOk();

        $page->assertSee('data-mh-modal-body', false)->assertSeeText('Review: Laser basics')->assertSee('data-testid="modalClose">Close</a>', false);
        $page->assertSeeInOrder(['Written by', 'Sample Reviewer', 'Course', 'Laser basics', 'Status', 'Answered',
            'Overall, how was the class?', 'Very good', 'Would you recommend this class to a friend?', 'Yes', 'More time on the cutter.', 'May we quote your comments', 'Yes'], false);
    }

    public function test_the_view_pictures_to_approve_asks_the_waiting_and_a_row_counts_its_pictures(): void
    {
        $this->holding(PermissionKey::EventsClassReviewView);
        $this->api->respond('GET', '/api/v1/classReviews', 200, A::list([R::answered(['pictures' => [R::picture('waits'), R::picture('shown', '2030-01-20T12:00:00Z')]])]));

        $page = $this->get('/admin/classReviews?pictures=waiting')->assertOk();

        $this->assertSame('waiting', $this->api->callsTo('GET', '/api/v1/classReviews')[0]['query']['pictures'] ?? null);
        $page->assertSeeText('Pictures to approve')->assertSee('data-label="Pictures">2, 1 to approve</td>', false);
    }

    public function test_a_picture_is_approved_from_the_reviews_tag_and_deleted_in_place(): void
    {
        $this->holding(PermissionKey::EventsClassReviewView, PermissionKey::EventsClassReviewPictureApprove, PermissionKey::EventsClassReviewPictureDelete);
        $waiting = A::id('waits');
        $this->api->respond('GET', '/api/v1/classReviews/'.R::REVIEW, 200, R::answered(['pictures' => [R::picture('waits'), R::picture('shown', '2030-01-20T12:00:00Z')]]));
        $page = '/admin/classReviews/'.R::REVIEW;

        $drawn = InPlace::part((string) $this->get($page)->assertOk()->getContent(), 'adminClassReviewPictures');
        $this->assertSame(1, substr_count($drawn, 'data-testid="approveClassReviewPictureForm"'), 'Only the picture waiting offers Approve.');
        $this->assertStringContainsString('data-testid="adminClassReviewPictureApproved">Approved', $drawn);
        $this->assertStringContainsString('src="/photos/classReviewPictures/'.$waiting.'"', $drawn);
        $this->api->respond('POST', '/api/v1/classReviews/'.R::REVIEW.'/pictures/'.$waiting.'/approve', 200, R::picture('waits', '2030-01-21T12:00:00Z'));
        $this->call('POST', $page.'/pictures/'.$waiting.'/approve', ['etag' => [$waiting => R::PICTURE_TAG]], [], [], InPlace::pressed('adminClassReviewPictures', url($page)))->assertNoContent();
        $this->api->respond('DELETE', '/api/v1/classReviews/'.R::REVIEW.'/pictures/'.$waiting, 204, null);
        $this->call('DELETE', $page.'/pictures/'.$waiting, [], [], [], InPlace::pressed('adminClassReviewPictures', url($page)))->assertNoContent();

        $this->assertSame(R::PICTURE_TAG, $this->api->callsTo('POST', '/api/v1/classReviews/'.R::REVIEW.'/pictures/'.$waiting.'/approve')[0]['headers']['If-Match'] ?? null, 'It is sent from the picture\'s version.');
        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/classReviews/'.R::REVIEW.'/pictures/'.$waiting));
    }

    public function test_approve_and_delete_are_drawn_disabled_without_their_permissions(): void
    {
        $this->holding(PermissionKey::EventsClassReviewView);
        $this->api->respond('GET', '/api/v1/classReviews/'.R::REVIEW, 200, R::answered(['pictures' => [R::picture('waits')]]));

        $page = $this->get('/admin/classReviews/'.R::REVIEW)->assertOk();

        AdminTestCase::assertControlDisabled($page, 'approveClassReviewPicture');
        AdminTestCase::assertControlDisabled($page, 'deleteClassReviewPicture');
    }
}
