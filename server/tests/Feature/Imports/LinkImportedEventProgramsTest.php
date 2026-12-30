<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\Imports\ImportLinkEnd;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\ImportType;
use App\Enums\Sessions\SessionRegistration;
use App\Models\Imports\ImportLink;
use App\Models\Programs\Program;
use App\Services\Imports\ImportLinks;
use App\Services\Programs\Programs;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ProgramNameMatch;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Programs\ProgramChange;
use Carbon\CarbonImmutable;
use Database\Fixtures\SessionFixture;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The one-off link-imported-event-programs links each program of type Event the import's sessions belong to
 * that no link of the source names, so the next run follows the source for it, and lists and leaves the
 * others with why (MIG-2, MIG-6, EVT-28).
 */
final class LinkImportedEventProgramsTest extends ImportsTestCase
{
    /** The script's artisan name. */
    private const string COMMAND = 'mh:oneoff:link-imported-event-programs';

    /** The tag that marks an event of type Event at the tests' sources. */
    private const string TOPIC = 'Imported Topic';

    public function test_a_dry_run_lists_each_program_to_link_and_writes_no_link(): void
    {
        $source = $this->eventSource();
        $tail = $this->tail();
        $this->held->hold(
            $source->name(),
            $this->sessionRecord('ev-1', "Sample Event One {$tail}", $this->moment(5)),
            $this->sessionRecord('ev-2', "Sample Event One {$tail}", $this->moment(12)),
            $this->sessionRecord('ev-3', "Sample Event Two {$tail}", $this->moment(6)),
        );
        $this->importFrom($source);
        $first = $this->unlinked($source, "Sample Event One {$tail}");
        $second = $this->unlinked($source, "Sample Event Two {$tail}");

        [$exit, $output] = $this->runCommand(self::COMMAND, ['--source' => $source->id->value]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Dry run: nothing was written.', $output);
        $this->assertStringContainsString($first->public_id, $output);
        $this->assertStringContainsString($second->public_id, $output);
        $this->assertStringContainsString('To link 2,', $output);
        $this->assertSame(0, $this->liveProgramLinks($source)->whereIn('program_id', [$first->id, $second->id])->count(), 'A dry run writes no link.');
    }

    public function test_a_program_linked_by_its_name_is_followed_by_the_next_run_its_prices_and_registration_the_sources(): void
    {
        $source = $this->eventSource();
        $title = 'Sample Event Three '.$this->tail();
        $start = $this->moment(5);
        $this->held->hold($source->name(), $this->sessionRecord('ev-1', $title, $start));
        $this->importFrom($source);
        $program = $this->unlinked($source, $title);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), $this->sessionRecord('ev-1', $title, $start, [ImportFields::MEMBER_PRICE => null, ImportFields::NONMEMBER_PRICE => null]));
        $this->importFrom($source);
        $this->assertSame([SessionRegistration::Here, [1500, 2500]], $this->registrationAndPrices($program), 'A program no link names is not followed.');

        [$exit, $output] = $this->runCommand(self::COMMAND, ['--source' => $source->id->value, '--dry-run' => 'no', '--for' => $this->people->person()->public_id]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Linked 1,', $output);
        $link = $this->liveProgramLinks($source)->where('program_id', $program->id)->sole();
        $this->assertSame(ProgramNameMatch::normalized($title), $link->source_reference, 'Linked by its name.');

        $this->importFrom($source);

        $this->assertSame([SessionRegistration::None, [null, null]], $this->registrationAndPrices($program), 'An event with no price at the source has no prices here, and nobody registers.');
        $this->assertNotSame($link->written_digest, $this->liveProgramLinks($source)->where('program_id', $program->id)->value('written_digest'), 'The run that follows it keeps the digest of what it wrote.');
    }

    public function test_a_program_with_a_session_not_the_imports_one_with_no_session_and_one_whose_name_another_holds_are_listed_and_left(): void
    {
        $source = $this->eventSource();
        $tail = $this->tail();
        $start = $this->moment(5);
        $this->held->hold(
            $source->name(),
            $this->sessionRecord('ev-1', "Sample Event Four {$tail}", $start),
            $this->sessionRecord('ev-2', "Sample Event Five {$tail}", $start),
            $this->sessionRecord('ev-3', "Sample Event Six {$tail}", $start),
        );
        $this->importFrom($source);
        $mixed = $this->unlinked($source, "Sample Event Four {$tail}");
        $sessions = $this->app->make(SessionFixture::class);
        $sessions->event($mixed->name, [], null, $this->moment(9), ['programId' => $mixed->public_id], publish: false);
        $empty = $sessions->eventProgram("Sample Event Seven {$tail}");
        $renamed = $this->unlinked($source, "Sample Event Six {$tail}");
        $this->assertInstanceOf(Program::class, $this->app->make(Programs::class)->change($renamed, new ProgramChange("SAMPLE event five {$tail}!", null, null, false, null, false, null, null)));

        [$exit, $output] = $this->runCommand(self::COMMAND, ['--source' => $source->id->value, '--dry-run' => 'no', '--for' => $this->people->person()->public_id]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString("{$mixed->name} ({$mixed->public_id}): left as it is, one of its sessions is not the import's.", $output);
        $this->assertStringContainsString("Sample Event Seven {$tail} ({$empty->public_id}): left as it is, it has no session.", $output);
        $this->assertStringContainsString("SAMPLE event five {$tail}! ({$renamed->public_id}): left as it is, the source's link from its name leads to another program.", $output);
        $this->assertStringContainsString('Nothing to change.', $output);
        $this->assertSame(0, $this->liveProgramLinks($source)->whereIn('program_id', [$mixed->id, $empty->id, $renamed->id])->count(), 'None is linked.');
    }

    /**
     * A source of the test's own that reads events, whose tag {@see TOPIC} marks an event of type Event.
     */
    private function eventSource(): InstalledPlugin
    {
        $source = $this->source(['readsEvents', 'readsOutlines']);
        $this->markEventTags($source, [self::TOPIC]);

        return $source;
    }

    /**
     * The program of type Event the import made for a title, with its link from the title ended, so no link
     * of the source names it while the import's links lead to its sessions.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $title  The title.
     */
    private function unlinked(InstalledPlugin $source, string $title): Program
    {
        $link = $this->liveProgramLinks($source)->where('source_reference', ProgramNameMatch::normalized($title))->sole();
        DB::transaction(fn (): ImportLink => $this->app->make(ImportLinks::class)->end($link, ImportLinkEnd::Undone));

        return $this->stored(Program::class)->whereKey($link->localId())->sole();
    }

    /**
     * A query over the source's live links of type `program`.
     *
     * @param  InstalledPlugin  $source  The source.
     * @return Builder<ImportLink>
     */
    private function liveProgramLinks(InstalledPlugin $source): Builder
    {
        return $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Program->value)->whereNull('ended_at');
    }

    /**
     * How a person comes to a program's sessions, and its first pricing level's two prices in minor units, as stored now.
     *
     * @param  Program  $program  The program.
     * @return array{0: SessionRegistration, 1: list<?int>}
     */
    private function registrationAndPrices(Program $program): array
    {
        $stored = $this->stored(Program::class)->whereKey($program->id)->sole();
        $level = DB::table('pricing_levels')->where('program_id', $program->id)->whereNull('retired_at')->orderBy('position')->first(['member_price_amount', 'nonmember_price_amount']);

        return [$stored->registration, [$level?->member_price_amount, $level?->nonmember_price_amount]];
    }

    /**
     * An event as a source holds it in full: for everyone, both prices, a seat limit, the tag that marks an
     * event of type Event, two hours long.
     *
     * @param  string  $externalId  The source's id.
     * @param  string  $title  Its title.
     * @param  CarbonImmutable  $start  Its start.
     * @param  array<string, string|int|null>  $more  Fields that replace or add to these; null leaves one out.
     */
    private function sessionRecord(string $externalId, string $title, CarbonImmutable $start, array $more = []): ImportedRecord
    {
        $fields = [
            ImportFields::TITLE => $title,
            ImportFields::DESCRIPTION => 'A sample description.',
            ImportFields::PLACE => 'The sample hall',
            ImportFields::AUDIENCE => ImportFields::AUDIENCE_EVERYONE,
            ImportFields::MEMBER_PRICE => 1500,
            ImportFields::NONMEMBER_PRICE => 2500,
            ImportFields::SEAT_LIMIT => 12,
            ImportFields::STARTS_AT => $start->format(\DateTimeInterface::ATOM),
            ImportFields::ENDS_AT => $start->addHours(2)->format(\DateTimeInterface::ATOM),
            ImportFields::tagField(0) => self::TOPIC,
        ];

        return new ImportedRecord(ImportType::Events, $externalId, array_filter([...$fields, ...$more], static fn (string|int|null $value): bool => $value !== null));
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
