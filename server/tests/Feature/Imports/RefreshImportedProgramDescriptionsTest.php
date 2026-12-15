<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\ImportType;
use App\Models\Imports\ImportLink;
use App\Models\Programs\Program;
use App\Services\Programs\Programs;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ProgramNameMatch;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Programs\ProgramChange;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Group;

/**
 * The one-off refresh-imported-program-descriptions (docs/design.md MIG-6, MIG-25, EVT-1): a dry run writes
 * nothing and says what would be written; a write gives a program the import made the description its
 * newest session at the source holds now, and leaves a program whose description a person changed as it is;
 * and a read the source refuses as over its limit is read again after a wait, and the run goes on.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class RefreshImportedProgramDescriptionsTest extends ImportsTestCase
{
    /** The script's artisan name. */
    private const string COMMAND = 'mh:oneoff:refresh-imported-program-descriptions';

    #[Group('slow')]
    public function test_a_program_the_import_made_takes_its_newest_events_description_and_one_a_person_changed_is_left(): void
    {
        $source = $this->source(['readsEvents', 'readsOutlines']);
        $this->markEventTags($source, []);
        $tail = $this->tail();
        $lathe = "Lathe Basics {$tail}";
        $welding = "Welding Basics {$tail}";
        $this->held->hold(
            $source->name(),
            $this->sessionRecord('ev-1', $lathe, $this->moment(5), 'Flattened words.'),
            $this->sessionRecord('ev-2', $lathe, $this->moment(9), 'Flattened words.'),
            $this->sessionRecord('ev-3', $welding, $this->moment(6), 'Flattened words.'),
        );
        $this->importFrom($source);
        $latheProgram = $this->madeProgram($source, $lathe);
        $weldingProgram = $this->madeProgram($source, $welding);
        $this->assertInstanceOf(Program::class, $this->app->make(Programs::class)->change($weldingProgram, new ProgramChange(null, 'Written by a person.', null, false, null, false, null, null)));
        $this->held->clear($source->name());
        $this->held->hold(
            $source->name(),
            $this->sessionRecord('ev-1', $lathe, $this->moment(5), "## Older\n\nNot this one."),
            $this->sessionRecord('ev-2', $lathe, $this->moment(9), "## Lathe\n\nBring **safety glasses**."),
            $this->sessionRecord('ev-3', $welding, $this->moment(6), '## Welding'),
        );

        [$dryExit, $dryOutput] = $this->runCommand(self::COMMAND, ['--source' => $source->id->value]);

        $this->assertSame(0, $dryExit, $dryOutput);
        $this->assertStringContainsString('Dry run: nothing was written.', $dryOutput);
        $this->assertStringContainsString("{$welding} ({$weldingProgram->public_id}): left as it is, a person changed its description.", $dryOutput);
        $this->assertStringContainsString('To write 1, changed by a person 1,', $dryOutput);
        $this->assertSame(['Flattened words.', 'Written by a person.'], [$this->descriptionOf($latheProgram), $this->descriptionOf($weldingProgram)], 'A dry run writes nothing.');

        [$exit, $output] = $this->runCommand(self::COMMAND, ['--source' => $source->id->value, '--dry-run' => 'no', '--for' => $this->people->person()->public_id]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Written 1, changed by a person 1,', $output);
        $this->assertSame("## Lathe\n\nBring **safety glasses**.", $this->descriptionOf($latheProgram), 'The newest event\'s description.');
        $this->assertSame('Written by a person.', $this->descriptionOf($weldingProgram), 'A person\'s description stands.');

        [$again, $second] = $this->runCommand(self::COMMAND, ['--source' => $source->id->value, '--dry-run' => 'no', '--for' => $this->people->person()->public_id]);

        $this->assertSame(0, $again, $second);
        $this->assertStringContainsString("{$lathe} ({$latheProgram->public_id}): unchanged, its description is the source's already.", $second, 'The script\'s own write is not a person\'s change.');
    }

    #[Group('slow')]
    public function test_a_read_refused_as_over_the_limit_is_read_again_after_a_wait_and_the_run_goes_on(): void
    {
        $source = $this->source(['readsEvents', 'readsOutlines']);
        $this->markEventTags($source, []);
        $title = 'Router Table Basics '.$this->tail();
        $this->held->hold($source->name(), $this->sessionRecord('ev-1', $title, $this->moment(5), 'Flattened words.'));
        $this->importFrom($source);
        $program = $this->madeProgram($source, $title);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), $this->sessionRecord('ev-1', $title, $this->moment(5), "## Router\n\nBring **ear protection**."));
        $this->held->refuseReads($source->name(), [1], new Refusal(RefusalCode::Unavailable, 'The account is over its limit of requests a minute.', 'Over.'));
        $waits = count($this->pause->waits);

        [$exit, $output] = $this->runCommand(self::COMMAND, ['--source' => $source->id->value, '--dry-run' => 'no', '--for' => $this->people->person()->public_id]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame([60], array_slice($this->pause->waits, $waits), 'One wait of a minute.');
        $this->assertStringContainsString('waiting a minute before reading again (try 1 of 5)', $output);
        $this->assertSame("## Router\n\nBring **ear protection**.", $this->descriptionOf($program), 'The batch was read again and written.');
    }

    /**
     * The program the import made for a title.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $title  The title.
     */
    private function madeProgram(InstalledPlugin $source, string $title): Program
    {
        $link = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Program->value)->where('source_reference', ProgramNameMatch::normalized($title))->sole();

        return $this->stored(Program::class)->whereKey($link->localId())->sole();
    }

    /**
     * A program's description as stored now.
     *
     * @param  Program  $program  The program.
     */
    private function descriptionOf(Program $program): string
    {
        return (string) $this->stored(Program::class)->whereKey($program->id)->value('description');
    }

    /**
     * A session as a source holds it in full, for everyone, with one tag, two hours long.
     *
     * @param  string  $externalId  The source's id.
     * @param  string  $title  Its title.
     * @param  CarbonImmutable  $start  Its start.
     * @param  string  $description  Its description.
     */
    private function sessionRecord(string $externalId, string $title, CarbonImmutable $start, string $description): ImportedRecord
    {
        return new ImportedRecord(ImportType::Events, $externalId, [
            ImportFields::TITLE => $title,
            ImportFields::DESCRIPTION => $description,
            ImportFields::PLACE => 'The sample hall',
            ImportFields::AUDIENCE => ImportFields::AUDIENCE_EVERYONE,
            ImportFields::MEMBER_PRICE => 1500,
            ImportFields::NONMEMBER_PRICE => 2500,
            ImportFields::SEAT_LIMIT => 12,
            ImportFields::STARTS_AT => $start->format(\DateTimeInterface::ATOM),
            ImportFields::ENDS_AT => $start->addHours(2)->format(\DateTimeInterface::ATOM),
            ImportFields::tagField(0) => 'Class Topic',
        ]);
    }

    /**
     * A moment some days from now, at six in the evening.
     *
     * @param  int  $days  How many days from now.
     */
    private function moment(int $days): CarbonImmutable
    {
        return CarbonImmutable::now()->utc()->addDays($days)->setTime(18, 0);
    }
}
