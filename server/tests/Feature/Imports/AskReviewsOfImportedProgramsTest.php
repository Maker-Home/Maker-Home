<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\ImportType;
use App\Models\Imports\ImportLink;
use App\Models\Programs\Program;
use App\Services\Programs\Programs;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ProgramNameMatch;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Programs\ProgramChange;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Group;

/**
 * The one-off ask-reviews-of-imported-programs (docs/design.md EVT-47, MIG-6): a dry run writes nothing and
 * says what would be turned on; a write has a program the import made that does not ask for reviews ask,
 * through the ordinary change of a program, and lists one that asks already as unchanged.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class AskReviewsOfImportedProgramsTest extends ImportsTestCase
{
    /** The script's artisan name. */
    private const string COMMAND = 'mh:oneoff:ask-reviews-of-imported-programs';

    #[Group('slow')]
    public function test_an_imported_program_not_asking_is_turned_on_one_asking_is_left_and_a_dry_run_writes_nothing(): void
    {
        $source = $this->source(['readsEvents', 'readsOutlines']);
        $this->markEventTags($source, []);
        $tail = $this->tail();
        $lathe = "Lathe Basics {$tail}";
        $welding = "Welding Basics {$tail}";
        $start = CarbonImmutable::now()->utc()->addDays(5)->setTime(18, 0);
        $this->held->hold($source->name(), $this->sessionRecord('ev-1', $lathe, $start), $this->sessionRecord('ev-2', $welding, $start));
        $this->importFrom($source);
        $latheProgram = $this->madeProgram($source, $lathe);
        $weldingProgram = $this->madeProgram($source, $welding);
        $this->assertInstanceOf(Program::class, $this->app->make(Programs::class)->change($latheProgram, new ProgramChange(null, null, null, false, null, false, null, null, reviewsAsked: false, reviewsAskedSent: true)));

        [$dryExit, $dryOutput] = $this->runCommand(self::COMMAND);

        $this->assertSame(0, $dryExit, $dryOutput);
        $this->assertStringContainsString('Dry run: nothing was written.', $dryOutput);
        $this->assertStringContainsString($latheProgram->public_id, $dryOutput);
        $this->assertFalse($this->asks($latheProgram), 'A dry run writes nothing.');

        [$exit, $output] = $this->runCommand(self::COMMAND, ['--dry-run' => 'no', '--for' => $this->people->person()->public_id]);

        $this->assertSame(0, $exit, $output);
        $this->assertTrue($this->asks($latheProgram));
        $this->assertStringContainsString("{$welding} ({$weldingProgram->public_id}): unchanged, it asks for reviews already.", $output);
        $this->assertStringContainsString('Turned on 1, unchanged ', $output);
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
     * Whether a program asks for reviews as stored now.
     *
     * @param  Program  $program  The program.
     */
    private function asks(Program $program): bool
    {
        return (bool) $this->stored(Program::class)->whereKey($program->id)->value('reviews_asked');
    }

    /**
     * A session as a source holds it in full, for everyone, with one tag, two hours long.
     *
     * @param  string  $externalId  The source's id.
     * @param  string  $title  Its title.
     * @param  CarbonImmutable  $start  Its start.
     */
    private function sessionRecord(string $externalId, string $title, CarbonImmutable $start): ImportedRecord
    {
        return new ImportedRecord(ImportType::Events, $externalId, [
            ImportFields::TITLE => $title,
            ImportFields::DESCRIPTION => 'What the class is about.',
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
}
