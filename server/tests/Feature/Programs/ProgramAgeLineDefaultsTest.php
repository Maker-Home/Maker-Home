<?php

declare(strict_types=1);

namespace Tests\Feature\Programs;

use App\Enums\Catalogue\Permission;
use App\Support\People\PeopleSettings;
use App\Support\Sessions\AgeLineSettings;

/**
 * Each band's default line on a new program (docs/design.md AGE-3): a program made with no lines takes each
 * band's default, a band given a line keeps it and a band left out takes its default, a default whose age
 * starts no band is not copied, a default changed later changes no program already made, and with no
 * defaults every band starts alone.
 */
final class ProgramAgeLineDefaultsTest extends ProgramsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings->set(PeopleSettings::AGE_BANDS, [0, 16, 18]);
    }

    public function test_with_no_defaults_a_new_program_starts_with_every_band_alone(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete]);

        $this->assertSame(['alone', 'alone', 'alone'], $this->lines($this->make($as, null)));
    }

    public function test_a_program_made_with_no_lines_takes_the_defaults_and_a_band_given_a_line_keeps_it(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete]);
        $this->settings->set(AgeLineSettings::DEFAULT_LINES, [['fromAge' => 0, 'line' => 'notAtAll'], ['fromAge' => 16, 'line' => 'withGuardian'], ['fromAge' => 12, 'line' => 'withGuardian']]);

        $this->assertSame(['notAtAll', 'withGuardian', 'alone'], $this->lines($this->make($as, null)), 'Who can come left out takes every default, and 12 starts no band.');
        $this->assertSame(['notAtAll', 'withGuardian', 'alone'], $this->lines($this->make($as, [])));
        $this->assertSame(['notAtAll', 'alone', 'notAtAll'], $this->lines($this->make($as, [['fromAge' => 16, 'line' => 'alone'], ['fromAge' => 18, 'line' => 'notAtAll']])));
    }

    public function test_a_default_changed_later_changes_no_program_already_made(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete]);
        $this->settings->set(AgeLineSettings::DEFAULT_LINES, [['fromAge' => 16, 'line' => 'withGuardian']]);
        $program = $this->make($as, null);

        $this->settings->set(AgeLineSettings::DEFAULT_LINES, [['fromAge' => 0, 'line' => 'notAtAll']]);

        $this->assertSame(['alone', 'withGuardian', 'alone'], $this->lines($program));
    }

    /**
     * Make a program through the operation.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  ?list<array{fromAge: int, line: string}>  $lines  The lines it is given; null leaves who can come out.
     * @return string Its id.
     */
    private function make(array $as, ?array $lines): string
    {
        $body = ['type' => 'class', 'name' => 'Program '.$this->ids->next()->value];
        if ($lines !== null) {
            $body['whoCanCome'] = ['audience' => 'everyone', 'ageLines' => $lines];
        }

        return (string) $this->callOperation('POST', '/api/v1/programs', $body, $this->making($as))->assertStatus(201)->json('id');
    }

    /**
     * Each band's line of a program, youngest first, as its read answers it.
     *
     * @param  string  $id  The program's id.
     * @return list<string>
     */
    private function lines(string $id): array
    {
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete]);

        return array_map(strval(...), array_column((array) $this->callOperation('GET', '/api/v1/programs/'.$id, headers: $as)->assertStatus(200)->json('whoCanCome.ageLines'), 'line'));
    }
}
