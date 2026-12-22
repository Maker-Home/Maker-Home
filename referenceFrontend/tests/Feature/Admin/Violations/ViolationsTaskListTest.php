<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Violations;

use App\ApiClient\PermissionKey;
use Tests\Feature\Admin\AdminTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\ViolationAnswers as V;

/**
 * The task list Violations to review (docs/design.md VIO-5, QUE-2), with the client faked: a task names the
 * person, their points and the threshold they reach, the newest counting violation's type and day, and leads to
 * that violation's page beside the person's.
 */
final class ViolationsTaskListTest extends AdminTestCase
{
    public function test_a_task_draws_the_points_the_threshold_and_the_newest_violation_and_leads_to_it(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersViolationView, PermissionKey::SystemTaskListView);
        $this->api->respond('GET', '/api/v1/taskLists/violationsToReview/tasks', 200, A::list([
            ['id' => A::id('task'), 'etag' => V::TAG, 'taskListKey' => 'violationsToReview', 'record' => ['type' => 'violation', 'id' => A::id('saw'), 'etag' => V::TAG], 'person' => ['id' => self::OTHER, 'etag' => self::PERSON_TAG, 'name' => 'Jordan Ellis'],
                'since' => self::at('-1 day'), 'assignee' => null, 'assignedAt' => null, 'title' => null, 'count' => null, 'lastSeenAt' => null, 'lastResolution' => null, 'fingerprint' => null, 'reimbursementRequest' => null,
                'accountingPosting' => null, 'violationReview' => ['points' => 2, 'threshold' => 'suspend', 'violationType' => ['id' => A::id('unsafe'), 'etag' => V::TYPE_TAG, 'name' => 'Unsafe tool use'], 'occurredAt' => '2030-01-10T15:00:00Z'],
                'notes' => [], 'securityEvent' => null, 'pluginId' => null, 'staleBackup' => null, 'teachingOffer' => null, 'instructorApplication' => null, 'refundNotMade' => null, 'personEarning' => null, 'sessionListing' => null, 'firstTerm' => null, 'sourceRoll' => null, 'unitToClear' => null],
        ]));
        $this->api->respond('GET', '/api/v1/taskLists', 200, A::list([['key' => 'violationsToReview', 'etag' => '"r9e906e8f27ae31e1de4c7e1b02a16d5b"', 'count' => 1, 'oldestSince' => null, 'resolvable' => false, 'yours' => true]]));

        $this->get('/admin/task-lists/violationsToReview')->assertOk()->assertSeeInOrder([
            'Violations to review', 'Jordan Ellis', '2 points, at the suspension threshold. Newest: Unsafe tool use',
            'href="http://localhost/admin/violations/'.A::id('saw').'" data-testid="itemLeadsTo">The violation</a>',
        ], false);
    }
}
