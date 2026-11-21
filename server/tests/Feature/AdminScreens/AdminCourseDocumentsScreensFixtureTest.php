<?php

declare(strict_types=1);

namespace Tests\Feature\AdminScreens;

use App\Services\SecondFactor\SecondFactorService;
use App\Services\SignInPages\Passwords;
use Database\Fixtures\AdminCourseDocumentsScreensFixture;
use Tests\Feature\Courses\CoursesTestCase;

/**
 * The fixture the browser spec of putting a course's documents in order builds with
 * (docs/codingStandards.md, Tests): its admin signs in with the password and an authenticator app, reads
 * the documents to choose from and puts the course's in another order through the real API; and its
 * course carries two documents, in order, titled with the caller's word, neither title the start of the
 * other.
 */
final class AdminCourseDocumentsScreensFixtureTest extends CoursesTestCase
{
    private const string PASSWORD = 'a sample password long enough';

    public function test_its_admin_puts_its_course_s_two_documents_in_another_order(): void
    {
        $fixture = $this->app->make(AdminCourseDocumentsScreensFixture::class);
        $admin = $fixture->admin(self::PASSWORD);
        $made = $fixture->course('Fixtureorder');
        $calls = $this->callers->admin($admin['person'])['headers'];
        $path = '/api/v1/courses/'.$made['course']->public_id;

        $read = $this->callOperation('GET', $path, null, $calls)->assertOk();
        $this->assertSame(['Fixtureorder rules', 'Fixtureorder handout'], $made['titles']);
        $this->assertSame($made['titles'], array_column((array) $read->json('documents'), 'title'));
        $this->assertFalse(str_starts_with($made['titles'][0], $made['titles'][1]) || str_starts_with($made['titles'][1], $made['titles'][0]));
        $this->callOperation('GET', '/api/v1/documents', null, $calls)->assertOk();
        $ids = array_column((array) $read->json('documents'), 'id');
        $this->callOperationFromRead('PATCH', $path, ['documentIds' => array_reverse($ids)], $calls)->assertOk()
            ->assertJsonPath('documents.*.title', array_reverse($made['titles']));

        $this->assertTrue($this->app->make(Passwords::class)->matches($admin['person'], self::PASSWORD));
        $this->assertTrue($this->app->make(SecondFactorService::class)->isSetUp($admin['person']));
        $this->assertCount(10, $admin['recoveryCodes']);
    }
}
