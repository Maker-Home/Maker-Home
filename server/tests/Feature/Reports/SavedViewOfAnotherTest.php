<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Models\Reports\SavedView;
use Illuminate\Support\Facades\DB;

/**
 * A saved view is its maker's own, and the step for records keeps it so by itself (docs/design.md REP-3,
 * R129, SEC-10, SEC-28): another person's view, changed with good input or bad or removed, is answered
 * exactly as an id that names nobody, even to a caller who may see its maker's name; nothing of the view is
 * in the answer, nothing of it changes, and each call counts one refusal against the caller, as an unknown
 * id does.
 */
final class SavedViewOfAnotherTest extends ReportsTestCase
{
    public function test_another_persons_saved_view_is_answered_as_an_unknown_id_and_left_as_it_was(): void
    {
        [, $owner] = $this->signedIn([Permission::ReportsReportRun, Permission::MembersPersonList]);
        [$other, $as] = $this->signedIn([Permission::ReportsReportRun, Permission::MembersPersonList, Permission::MembersPersonView]);
        $made = $this->callOperation('POST', '/api/v1/savedViews', ['reportKey' => 'peopleList', 'name' => 'Kept to its maker', 'parameters' => ['standing' => 'good']], [...$owner, 'Idempotency-Key' => $this->ids->next()->value])->assertStatus(201);
        $viewId = (string) $made->json('id');
        $before = $this->stored(SavedView::class)->where('public_id', $viewId)->firstOrFail()->toArray();
        $audited = DB::table('audit_entries')->count();
        $calls = [
            'changeSavedView with good input' => ['PATCH', ['name' => 'Taken over', 'parameters' => []]],
            'changeSavedView with bad input' => ['PATCH', ['undeclared' => true]],
            'removeSavedView' => ['DELETE', null],
        ];

        foreach ($calls as $call => [$method, $body]) {
            $refused = $this->refusals($other);
            $theirs = $this->callOperation($method, '/api/v1/savedViews/'.$viewId, $body, $as);
            $afterTheirs = $this->refusals($other);
            $unknown = $this->callOperation($method, '/api/v1/savedViews/'.$this->ids->next()->value, $body, $as);

            $unknown->assertStatus(404)->assertJsonPath('error.code', 'notFound');
            $this->assertSame($unknown->getStatusCode(), $theirs->getStatusCode(), "{$call} is answered with the status of nobody.");
            $this->assertSame($unknown->getContent(), $theirs->getContent(), "{$call} is answered in the words of nobody.");
            $this->assertStringNotContainsString($viewId, (string) $theirs->getContent());
            $this->assertStringNotContainsString('Kept to its maker', (string) $theirs->getContent());
            $this->assertSame([$refused + 1, $afterTheirs + 1], [$afterTheirs, $this->refusals($other)], "{$call} counts one refusal, as an unknown id does.");
        }
        $this->assertSame($before, $this->stored(SavedView::class)->where('public_id', $viewId)->firstOrFail()->toArray(), 'The view is as its maker left it.');
        $this->assertSame($audited, DB::table('audit_entries')->count(), 'Nothing was written.');
    }

    /**
     * How many refusals of a permission are counted against a person.
     *
     * @param  Person  $person  The person calling.
     */
    private function refusals(Person $person): int
    {
        return (int) DB::table('security_events')->where('kind', 'permissionRefused')->where('subject', 'person:'.$person->public_id)->sum('count');
    }
}
