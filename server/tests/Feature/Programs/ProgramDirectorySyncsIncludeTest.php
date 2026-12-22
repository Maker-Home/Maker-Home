<?php

declare(strict_types=1);

namespace Tests\Feature\Programs;

use App\Enums\Catalogue\Permission;

/**
 * The chat channels synced with a program's completers come with the program's read (docs/design.md API-25, R577,
 * SLK-4): the include `directorySyncs` is the first page of the list of directory syncs kept to the set
 * completedProgram and the program, as that list answers it, under the list's permission, and is left out of
 * everything for a caller without it.
 */
final class ProgramDirectorySyncsIncludeTest extends ProgramsTestCase
{
    public function test_the_programs_syncs_are_the_lists_first_page_and_left_out_without_its_permission(): void
    {
        $program = $this->programs->forMembers();
        [, $as] = $this->signedIn([Permission::EventsProgramView, Permission::MessagesDirectorySyncView]);
        [, $without] = $this->signedIn([Permission::EventsProgramView]);

        $read = $this->callOperation('GET', '/api/v1/programs/'.$program->public_id.'?include=directorySyncs', headers: $as)->assertStatus(200);
        $list = $this->callOperation('GET', '/api/v1/directorySyncs?set=completedProgram&recordId='.$program->public_id.'&returnTotalSize=true', headers: $as)->assertStatus(200);
        $refused = $this->callOperation('GET', '/api/v1/programs/'.$program->public_id.'?include=directorySyncs', headers: $without)->assertStatus(200);

        $this->assertSame(['directorySyncs'], $read->json('includable'));
        $this->assertSame([$list->json('items'), $list->json('nextCursor'), $list->json('totalSize')], [$read->json('included.directorySyncs.items'), $read->json('included.directorySyncs.nextCursor'), $read->json('included.directorySyncs.totalSize')], 'The syncs are their list\'s first page, kept to the program.');
        $this->assertSame([[], [], []], [$refused->json('includable'), (array) $refused->json('included'), $refused->json('includeWaiting')], 'A role that reads programs alone is offered none.');
    }
}
