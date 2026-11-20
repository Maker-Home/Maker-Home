<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\EventGround\AgeLine;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventPlaceType;
use App\Enums\Events\EventRegistration;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Imports\ImportOutcome;
use App\Enums\Integrations\ImportType;
use App\Http\Requests\EventCategories\EventCategoryName;
use App\Http\Requests\Events\EventFields;
use App\Listeners\Registrations\TellRegistrationsOfMovedEvent;
use App\Models\EventCategories\EventCategory;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Services\EventCategories\EventCategories;
use App\Services\Events\EventBook;
use App\Support\Documents\DocumentText;
use App\Support\Events\EventFacts;
use App\Support\Events\EventInput;
use App\Support\Events\EventPlaceInput;
use App\Support\Events\EventSchedule;
use App\Support\Events\MeetingInput;
use App\Support\Imports\ImportEventsRead;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportTally;
use App\Support\Memberships\Money;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Validation\Factory as ValidationFactory;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Brings a source's events as live general events here (docs/design.md MIG-6, MIG-22, MIG-23, EVT-1,
 * EVT-6, EVT-28, EVT-29): each event the source gives is made, or changed where it is linked already,
 * through the events part's writer, {@see EventBook}, and nowhere else. Its member's and nonmember's prices
 * are copied, and a person registers and pays here, while the source may still take registrations for
 * the same event.
 *
 * An event is a general event, with the source's title, description and meetings. Its place is always a
 * place elsewhere, with the source's words: no area is named, held or opened, since the source's place is
 * free text. Who it is for is the source's: for everyone, or for members; one the source shows to its
 * admins alone is made a draft for members, never published. How a person comes is {@see registrationOf()}.
 * Its seat limit is the source's, and none given is no limit. Each tag is matched, trimmed and without
 * regard to case, to a category in use of that name, and one is made where none in use or retired has it;
 * a tag whose only category of that name is retired brings none. The first {@see EventBook::MOST_CATEGORIES}
 * are taken in the source's order, and one more is listed as a difference. A value the operation's own
 * limits would refuse ({@see EventFields}), an event with no end, no place, no meeting or no category left,
 * and any refusal of the events part, list the event not placed, with the words of the limit or refusal.
 *
 * Taken where the design is silent: everything else an event has (the waiver, the guest limit, the refund
 * terms, the waiting list, what its registrations open) is what a new general event takes when nothing is
 * sent, so a registration made here follows this system's terms; and an imported event that is published is
 * published at the moment of the run that makes it, as calendars do, since the source gives no moment of
 * publishing and the import claims nothing it did not see.
 *
 * A linked event read in full is compared with what was read, and only what differs is changed, with the
 * events part's change of facts, of times and place (a move gives the reason that it moved in the old
 * member system) and publishing. Nothing different is unchanged. A refusal of any of them changes nothing
 * of that event and is listed as a difference, as is a published event the source now shows to its admins
 * alone, since a published event is never taken back, and one still to come that would lose a price it
 * needs. An event made here, never linked, is never touched.
 *
 * Everything is written as the import, so nothing is announced and nobody is posted to or charged (MIG-22,
 * MIG-23): no hook, no outside listing, no chat post and no webhook. The one thing a run tells anybody is a
 * move: where a run moves a linked event, the people registered here for it are sent the notice a move by an
 * admin sends them ({@see TellRegistrationsOfMovedEvent::tell()}), in the move's own transaction, since they
 * registered and paid here and are told of a move as of any. An event with no registration here tells
 * nobody. From a source that gives outlines, what is kept of each event read in full is the last
 * moment its outline gives, with whether it was brought ({@see ImportedDocuments}). A brought event keeps it
 * only from a run that began to read after that moment, so an ended event that was brought is read in full
 * once after it ends, and again only when the source moves its end. An event not placed keeps it whether it
 * has ended or not: it is still read in full on every run, but after the others. While a link cannot name an
 * event, no event is read.
 */
final readonly class EventImport
{
    /** The type a run's lines name an event by. */
    private const string LINE_TYPE = 'events';

    /** Why a published event moved, as people read it. */
    public const string MOVE_REASON = 'Moved in the old member system.';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction each event is placed in. Its default connection is asked at each call.
     * @param  ImportLinks  $links  The link of each event brought.
     * @param  ImportLinkColumns  $columns  Whether a link can name an event.
     * @param  ImportedDocuments  $documents  What is kept of each event read in full.
     * @param  EventBook  $book  The events part's writer.
     * @param  EventCategories  $categories  Makes the category a tag names, where there is none.
     * @param  SettingsReader  $settings  The organization's currency.
     * @param  ValidationFactory  $validation  Holds what is read to the operation's own limits.
     * @param  TellRegistrationsOfMovedEvent  $moves  Tells the people registered here for an event a run moves.
     * @param  PublicIdGenerator  $ids  Tells one move from another, so each person is told of it once.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ImportLinks $links,
        private ImportLinkColumns $columns,
        private ImportedDocuments $documents,
        private EventBook $book,
        private EventCategories $categories,
        private SettingsReader $settings,
        private ValidationFactory $validation,
        private TellRegistrationsOfMovedEvent $moves,
        private PublicIdGenerator $ids,
    ) {}

    /**
     * Whether a link can name an event, and so whether a run reads events.
     */
    public function ready(): bool
    {
        return $this->columns->linksEvents();
    }

    /**
     * Of the events a source's list gives as outlines, the source's ids of those to read in full, in the
     * order they are read: first those not linked here that no run has read in full and failed to place,
     * so each run that reads one group brings events it has not brought before until none is left; then the
     * linked ones, which an event still to come is on every run; last those not linked here that an earlier
     * run read in full and did not place, so events the source keeps giving that cannot be placed never hold
     * the others back. In each, those not ended when the run began to read come first, by their start, then
     * the ended ones, newest first. An event is read in full where it gives an end and has nothing kept, or
     * its kept moment differs from the end it gives now, or it was not brought, or it had not ended when the
     * run began to read. One that gives no end is never read in full.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  list<ImportedRecord>  $listed  Every event as the source's list shows it.
     * @param  \DateTimeImmutable  $began  When the run began to read.
     * @return list<string>
     */
    public function toReadInFull(int $pluginId, array $listed, \DateTimeImmutable $began): array
    {
        $kept = $this->documents->keptRowsOf($pluginId, ImportType::Events);
        $linked = $this->links->linkedAmong($pluginId, ImportLinkType::Event, array_map(static fn (ImportedRecord $record): string => $record->outsideId, $listed));
        $order = [];
        foreach ($listed as $record) {
            $end = ImportFields::moment($record->fields, ImportFields::ENDS_AT);
            if (! $end instanceof \DateTimeImmutable) {
                continue;
            }
            $start = ImportFields::moment($record->fields, ImportFields::STARTS_AT);
            $start = $start instanceof \DateTimeImmutable ? $start : $end;
            $row = $kept[$record->outsideId] ?? null;
            $over = $end <= $began;
            if ($row !== null && $row['moment'] === ImportedDocuments::momentOf($end) && $row['brought'] && $over) {
                continue;
            }
            $tier = match (true) {
                isset($linked[$record->outsideId]) => 1,
                $row !== null && ! $row['brought'] => 2,
                default => 0,
            };
            $order[] = [$record->outsideId, $tier, $over, $start];
        }
        usort($order, static fn (array $a, array $b): int => [$a[1], $a[2]] <=> [$b[1], $b[2]] ?: ($a[2] ? $b[3] <=> $a[3] : $a[3] <=> $b[3]));

        return array_map(static fn (array $one): string => $one[0], $order);
    }

    /**
     * Place every event a whole run read: each read in full is made or changed, each that waits for a read
     * in full is counted, and one whose list gives no end is listed not placed. Each event is placed in a
     * transaction of its own. From a source that gives outlines, each read in full is kept as read: one
     * ended when the run began, with whether it was brought; one still to come and not placed, as not
     * brought, which puts it after the others the next time; and one still to come that is placed keeps
     * nothing, so it is read in full once more after it ends.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportEventsRead  $read  What was read of the source's events.
     * @param  ImportTally  $tally  What the run has done.
     */
    public function placeAll(int $pluginId, ImportEventsRead $read, ImportTally $tally): void
    {
        $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
        $toBring = 0;
        $kept = $read->fromOutlines ? $this->documents->keptRowsOf($pluginId, ImportType::Events) : [];
        foreach ($read->listed as $record) {
            $tally->read(ImportType::Events, $record->outsideId);
            $end = ImportFields::moment($record->fields, ImportFields::ENDS_AT);
            if (! $end instanceof \DateTimeImmutable) {
                $tally->unplaced(self::LINE_TYPE, $record->outsideId, $end === false ? 'Its end is not a moment with an offset.' : 'It gives no end.');

                continue;
            }
            $full = $read->full[$record->outsideId] ?? null;
            if ($full === null) {
                $toBring += isset($read->waiting[$record->outsideId]) ? 1 : 0;

                continue;
            }
            $brought = $this->place($pluginId, $full, $currency, $tally);
            if (! $read->fromOutlines) {
                continue;
            }
            if ($end < $read->began || ! $brought) {
                $this->connections->connection()->transaction(function () use ($pluginId, $record, $end, $brought): void {
                    $this->documents->keep($pluginId, ImportType::Events, $record->outsideId, $end, $brought);
                });
            } elseif (isset($kept[$record->outsideId])) {
                $this->connections->connection()->transaction(function () use ($pluginId, $record): void {
                    $this->documents->forget($pluginId, ImportType::Events, $record->outsideId);
                });
            }
        }
        $tally->eventsRead($read->fromOutlines, $toBring);
    }

    /**
     * How a person comes to an event the import brings: where either price is given, they register here,
     * and a price not given is not offered; where neither is, nobody registers. The import never makes an
     * event that a person signs up for somewhere else.
     *
     * @param  ?int  $memberPrice  The member's price given, in minor units; null for none.
     * @param  ?int  $nonmemberPrice  The nonmember's price given, in minor units; null for none.
     */
    private static function registrationOf(?int $memberPrice, ?int $nonmemberPrice): EventRegistration
    {
        return $memberPrice !== null || $nonmemberPrice !== null ? EventRegistration::Here : EventRegistration::None;
    }

    /**
     * Place one event read in full: make it where it is not linked, change it where it is.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportedRecord  $record  The event in full.
     * @param  string  $currency  The organization's currency.
     * @param  ImportTally  $tally  What the run has done.
     * @return bool Whether the event is linked here once it is placed.
     */
    private function place(int $pluginId, ImportedRecord $record, string $currency, ImportTally $tally): bool
    {
        $wanted = $this->wanted($record, $currency);
        $link = $this->links->find($pluginId, ImportLinkType::Event, $record->outsideId);
        if (is_string($wanted)) {
            if ($link === null) {
                $tally->unplaced(self::LINE_TYPE, $record->outsideId, $wanted);
            } else {
                $tally->count(ImportOutcome::Unchanged);
                $tally->difference(self::LINE_TYPE, $record->outsideId, $wanted);
            }

            return $link !== null;
        }
        $event = $link === null ? null : Event::query()->whereKey($link->localId())->first();
        if ($event === null) {
            return $this->bring($pluginId, $record->outsideId, $wanted, $tally);
        }
        $this->change($event, $record->outsideId, $wanted, $currency, $tally);

        return true;
    }

    /**
     * Make an event not linked yet, with its categories, and link it, in one transaction: a refusal undoes
     * every category made for it.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $outsideId  The source's id for it.
     * @param  array{title: ?string, description: string, place: string, audience: EventAudience, published: bool, memberPrice: ?Money, nonmemberPrice: ?Money, seats: ?int, meetings: list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}>, tags: list<string>}  $wanted  What was read.
     * @param  ImportTally  $tally  What the run has done.
     * @return bool Whether it was made.
     */
    private function bring(int $pluginId, string $outsideId, array $wanted, ImportTally $tally): bool
    {
        $connection = $this->connections->connection();
        $connection->beginTransaction();
        try {
            [$categories, $notes] = $this->categoriesOf($wanted['tags']);
            if ($categories === []) {
                $connection->rollBack();
                $tally->unplaced(self::LINE_TYPE, $outsideId, 'It has no tag, and an event here names at least one category.');

                return false;
            }
            $made = $this->book->bring(
                $this->input($wanted, $categories, ['title', 'description', 'categoryIds', 'whoCanCome', 'registration', 'seats', 'prices.member', 'prices.nonmember']),
                new EventPlaceInput(EventPlaceType::Elsewhere, words: $wanted['place']),
                array_map(static fn (array $span): MeetingInput => new MeetingInput(null, $span[0], $span[1]), $wanted['meetings']),
                $wanted['published'],
            );
            if ($made instanceof Refusal) {
                $connection->rollBack();
                $tally->unplaced(self::LINE_TYPE, $outsideId, self::wordsOf($made));

                return false;
            }
            $this->links->link($pluginId, ImportLinkType::Event, $outsideId, $made->id);
            $connection->commit();
        } catch (\Throwable $thrown) {
            $connection->rollBack();

            throw $thrown;
        }
        $tally->count(ImportOutcome::Made);
        foreach ($notes as $note) {
            $tally->difference(self::LINE_TYPE, $outsideId, $note);
        }

        return true;
    }

    /**
     * Change a linked event to what was read, only where it differs, in one transaction: a refusal of any
     * step undoes every step and is listed as a difference.
     *
     * @param  Event  $event  The linked event.
     * @param  string  $outsideId  The source's id for it.
     * @param  array{title: ?string, description: string, place: string, audience: EventAudience, published: bool, memberPrice: ?Money, nonmemberPrice: ?Money, seats: ?int, meetings: list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}>, tags: list<string>}  $wanted  What was read.
     * @param  string  $currency  The organization's currency.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function change(Event $event, string $outsideId, array $wanted, string $currency, ImportTally $tally): void
    {
        $connection = $this->connections->connection();
        $connection->beginTransaction();
        try {
            [$categories, $notes] = $this->categoriesOf($wanted['tags']);
            $outcome = $categories === []
                ? new Refusal(RefusalCode::Malformed, 'It has no tag, and an event here names at least one category.', 'Every tag of the event brings no category here.')
                : $this->changed($event, $wanted, $categories, $currency);
            if ($outcome instanceof Refusal) {
                $connection->rollBack();
                $tally->count(ImportOutcome::Unchanged);
                $tally->difference(self::LINE_TYPE, $outsideId, 'It differs here, and is not changed: '.self::wordsOf($outcome));

                return;
            }
            $connection->commit();
        } catch (\Throwable $thrown) {
            $connection->rollBack();

            throw $thrown;
        }
        $tally->count($outcome ? ImportOutcome::Changed : ImportOutcome::Unchanged);
        foreach ($notes as $note) {
            $tally->difference(self::LINE_TYPE, $outsideId, $note);
        }
    }

    /**
     * Make each change a linked event needs, in the open transaction: its facts, its times and place, and
     * its publishing, each only where it differs.
     *
     * @param  Event  $event  The linked event.
     * @param  array{title: ?string, description: string, place: string, audience: EventAudience, published: bool, memberPrice: ?Money, nonmemberPrice: ?Money, seats: ?int, meetings: list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}>, tags: list<string>}  $wanted  What was read.
     * @param  list<EventCategory>  $categories  The categories its tags bring.
     * @param  string  $currency  The organization's currency.
     * @return bool|Refusal Whether anything changed; the first refusal met.
     */
    private function changed(Event $event, array $wanted, array $categories, string $currency): bool|Refusal
    {
        $published = $event->published_at !== null;
        if ($published && ! $wanted['published']) {
            return new Refusal(RefusalCode::Malformed, 'The source shows it to its admins alone, and a published event is never taken back. Cancel it here if it should not be shown.', 'A published event is never made a draft.');
        }
        $current = $this->book->factsOf($event);
        $registration = self::registrationOf($wanted['memberPrice']?->amount, $wanted['nonmemberPrice']?->amount);
        [$member, $nonmember, , $seats] = EventFacts::pricesAndSeats($registration, $event->private, $wanted['audience'], $currency, $wanted['memberPrice'], $wanted['nonmemberPrice'], null, $wanted['seats']);
        $same = static fn (?Money $a, ?Money $b): bool => $a?->amount === $b?->amount && $a?->currency === $b?->currency;
        $keys = array_map(static fn (EventCategory $category): int => $category->id, $categories);
        $had = $current->categoryKeys;
        sort($keys);
        sort($had);
        $sent = [];
        if ($current->title !== $wanted['title']) {
            $sent[] = 'title';
        }
        if ($current->description !== $wanted['description']) {
            $sent[] = 'description';
        }
        if ($keys !== $had) {
            $sent[] = 'categoryIds';
        }
        if ($current->whoCanCome?->audience !== $wanted['audience']) {
            $sent[] = 'whoCanCome';
        }
        if ($current->registration !== $registration || $current->seats !== $seats || ! $same($current->memberPrice, $member) || ! $same($current->nonmemberPrice, $nonmember)) {
            array_push($sent, 'registration', 'seats', 'prices.member', 'prices.nonmember');
        }
        $meetings = $this->book->meetingsOf([$event])[$event->id] ?? [];
        if ($published && ! $this->book->isOver($meetings)) {
            $lacks = EventBook::lacksToPublish(true, true, true, $registration, $wanted['audience'], $member, $nonmember, false);
            if ($lacks !== []) {
                return EventBook::incomplete($lacks);
            }
        }
        $any = false;
        if ($sent !== []) {
            $changed = $this->book->change($event, $this->input($wanted, $categories, $sent, $current->whoCanCome?->ageLines->all() ?? []));
            if ($changed instanceof Refusal) {
                return $changed;
            }
            $any = true;
        }
        if (! $this->sameSchedule($event, $meetings, $wanted)) {
            usort($meetings, static fn (EventMeeting $a, EventMeeting $b): int => $a->starts_at <=> $b->starts_at);
            $inputs = [];
            foreach ($wanted['meetings'] as $index => $span) {
                $inputs[] = new MeetingInput(($meetings[$index] ?? null)?->public_id, $span[0], $span[1]);
            }
            $moved = $this->book->schedule($event, new EventSchedule($inputs, new EventPlaceInput(EventPlaceType::Elsewhere, words: $wanted['place']), self::MOVE_REASON), true);
            if ($moved instanceof Refusal) {
                return $moved;
            }
            $this->moves->tell($moved, $this->ids->next()->value);
            $any = true;
        }
        if (! $published && $wanted['published']) {
            $done = $this->book->publish($event);
            if ($done instanceof Refusal) {
                return $done;
            }
            $any = true;
        }

        return $any;
    }

    /**
     * Whether a linked event's place and meetings are what was read.
     *
     * @param  Event  $event  The event.
     * @param  list<EventMeeting>  $meetings  Its meetings.
     * @param  array{place: string, meetings: list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}>}  $wanted  What was read.
     */
    private function sameSchedule(Event $event, array $meetings, array $wanted): bool
    {
        if ($event->place_type !== EventPlaceType::Elsewhere || $event->place_words !== $wanted['place'] || count($meetings) !== count($wanted['meetings'])) {
            return false;
        }
        usort($meetings, static fn (EventMeeting $a, EventMeeting $b): int => $a->starts_at <=> $b->starts_at);
        foreach ($wanted['meetings'] as $index => [$start, $end]) {
            if ($meetings[$index]->starts_at->getTimestamp() !== $start->getTimestamp() || $meetings[$index]->ends_at->getTimestamp() !== $end->getTimestamp()) {
                return false;
            }
        }

        return true;
    }

    /**
     * The facts sent to the events part.
     *
     * @param  array{title: ?string, description: string, audience: EventAudience, memberPrice: ?Money, nonmemberPrice: ?Money, seats: ?int}  $wanted  What was read.
     * @param  list<EventCategory>  $categories  The categories its tags bring.
     * @param  list<string>  $sent  The facts sent, each one of {@see EventInput::FIELDS}.
     * @param  array<int, AgeLine>  $ageLines  The age lines sent with who can come, keyed by the age each band starts at: the event's own as they stand, since a run changes only what the source gives, and none for an event made.
     */
    private function input(array $wanted, array $categories, array $sent, array $ageLines = []): EventInput
    {
        return new EventInput(
            $sent,
            title: $wanted['title'],
            description: $wanted['description'],
            categoryIds: array_map(static fn (EventCategory $category): string => $category->public_id, $categories),
            audience: $wanted['audience'],
            registration: self::registrationOf($wanted['memberPrice']?->amount, $wanted['nonmemberPrice']?->amount),
            seats: $wanted['seats'],
            memberPrice: $wanted['memberPrice'],
            nonmemberPrice: $wanted['nonmemberPrice'],
            ageLines: array_map(static fn (int $fromAge, AgeLine $line): array => ['fromAge' => $fromAge, 'line' => $line], array_keys($ageLines), array_values($ageLines)),
        );
    }

    /**
     * The categories an event's tags bring, in the source's order, the first
     * {@see EventBook::MOST_CATEGORIES} of them, each found in use by its name, trimmed and without regard to
     * case, or made where no category in use or retired has it; with a note for each tag that brings none
     * because a category's name could not be it, and one where more were brought than an event names.
     *
     * @param  list<string>  $tags  The tags, trimmed.
     * @return array{0: list<EventCategory>, 1: list<string>}
     */
    private function categoriesOf(array $tags): array
    {
        $found = [];
        $notes = [];
        foreach ($tags as $tag) {
            $name = $this->validation->make(['name' => $tag], ['name' => EventCategoryName::RULES]);
            if ($name->fails()) {
                $notes[] = 'A tag brings no category: '.$name->errors()->first();

                continue;
            }
            $named = EventCategory::query()->whereRaw('lower(trim(name)) = ?', [mb_strtolower($tag)])->orderByRaw('retired_at is not null')->orderBy('id')->get();
            $inUse = $named->first(static fn (EventCategory $category): bool => $category->retired_at === null);
            if ($inUse === null && $named->isNotEmpty()) {
                continue;
            }
            $category = $inUse ?? $this->categories->create($tag);
            $found[$category->id] ??= $category;
        }
        $found = array_values($found);
        if (count($found) > EventBook::MOST_CATEGORIES) {
            $notes[] = 'It has more than '.EventBook::MOST_CATEGORIES.' tags, so only the first '.EventBook::MOST_CATEGORIES.' are its categories here.';
            $found = array_slice($found, 0, EventBook::MOST_CATEGORIES);
        }

        return [$found, $notes];
    }

    /**
     * What a record of an event in full says it is, held to the operation's own limits; the words of why it
     * cannot be placed otherwise.
     *
     * @param  ImportedRecord  $record  The event in full.
     * @param  string  $currency  The organization's currency.
     * @return array{title: ?string, description: string, place: string, audience: EventAudience, published: bool, memberPrice: ?Money, nonmemberPrice: ?Money, seats: ?int, meetings: list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}>, tags: list<string>}|string
     */
    private function wanted(ImportedRecord $record, string $currency): array|string
    {
        $fields = $record->fields;
        $end = ImportFields::moment($fields, ImportFields::ENDS_AT);
        if (! $end instanceof \DateTimeImmutable) {
            return $end === false ? 'Its end is not a moment with an offset.' : 'It gives no end.';
        }
        $place = ImportFields::text($fields, ImportFields::PLACE);
        if ($place === null) {
            return 'It gives no place.';
        }
        $audience = match (ImportFields::text($fields, ImportFields::AUDIENCE) ?? ImportFields::AUDIENCE_EVERYONE) {
            ImportFields::AUDIENCE_EVERYONE => EventAudience::Everyone,
            ImportFields::AUDIENCE_MEMBERS, ImportFields::AUDIENCE_ADMINS => EventAudience::Members,
            default => null,
        };
        if ($audience === null) {
            return 'Who it is for is not one of everyone, members and admins.';
        }
        $prices = [];
        foreach ([ImportFields::MEMBER_PRICE => 'member', ImportFields::NONMEMBER_PRICE => 'nonmember'] as $field => $who) {
            $amount = ImportFields::amount($fields, $field);
            if ($amount === false || ($amount !== null && $amount < 0)) {
                return "Its {$who}'s price is not a whole number of minor units, 0 or more.";
            }
            $prices[$who] = $amount === null ? null : new Money($amount, $currency);
        }
        $seats = ImportFields::amount($fields, ImportFields::SEAT_LIMIT);
        if ($seats === false || ($seats !== null && $seats < 1)) {
            return 'Its seat limit is not a whole number above zero.';
        }
        $meetings = [];
        for ($index = 0; array_key_exists(ImportFields::meetingField($index, ImportFields::STARTS_AT), $fields); $index++) {
            $start = ImportFields::moment($fields, ImportFields::meetingField($index, ImportFields::STARTS_AT));
            $finish = ImportFields::moment($fields, ImportFields::meetingField($index, ImportFields::ENDS_AT));
            if (! $start instanceof \DateTimeImmutable || ! $finish instanceof \DateTimeImmutable) {
                return 'A meeting\'s start or end is not a moment with an offset.';
            }
            $meetings[] = [$start, $finish];
        }
        if ($meetings === []) {
            return 'It gives no meeting.';
        }
        $tags = [];
        for ($index = 0; array_key_exists(ImportFields::tagField($index), $fields); $index++) {
            $tag = ImportFields::text($fields, ImportFields::tagField($index));
            if ($tag !== null) {
                $tags[] = $tag;
            }
        }
        $title = ImportFields::text($fields, ImportFields::TITLE);
        $description = DocumentText::body(is_string($fields[ImportFields::DESCRIPTION] ?? null) ? trim($fields[ImportFields::DESCRIPTION]) : '');
        $refused = $this->beyondLimits($title, $description, $place, $prices, $seats, $meetings);
        if ($refused !== null) {
            return $refused;
        }

        return [
            'title' => $title,
            'description' => $description,
            'place' => $place,
            'audience' => $audience,
            'published' => ImportFields::text($fields, ImportFields::AUDIENCE) !== ImportFields::AUDIENCE_ADMINS,
            'memberPrice' => $prices['member'],
            'nonmemberPrice' => $prices['nonmember'],
            'seats' => $seats,
            'meetings' => $meetings,
            'tags' => $tags,
        ];
    }

    /**
     * The words of the first of the operation's own limits that what was read goes beyond; null where it
     * keeps to every one.
     *
     * @param  ?string  $title  The title.
     * @param  string  $description  The description.
     * @param  string  $place  The words of where it is.
     * @param  array<string, ?Money>  $prices  The prices given, by whose.
     * @param  ?int  $seats  The seat limit.
     * @param  list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}>  $meetings  The meetings.
     */
    private function beyondLimits(?string $title, string $description, string $place, array $prices, ?int $seats, array $meetings): ?string
    {
        $body = [
            'description' => $description,
            'place' => ['type' => EventPlaceType::Elsewhere->value, 'words' => $place],
            'meetings' => array_map(static fn (array $span): array => ['startsAt' => $span[0]->format(\DateTimeInterface::ATOM), 'endsAt' => $span[1]->format(\DateTimeInterface::ATOM)], $meetings),
        ];
        if ($title !== null) {
            $body['title'] = $title;
        }
        if ($seats !== null) {
            $body['seats'] = $seats;
        }
        foreach ($prices as $who => $price) {
            if ($price !== null) {
                $body['prices'][$who] = ['amount' => $price->amount, 'currency' => $price->currency];
            }
        }
        $validator = $this->validation->make($body, [...EventFields::factRules(), ...EventFields::placeRules(true), ...EventFields::meetingRules(false)]);

        return $validator->fails() ? (string) $validator->errors()->first() : null;
    }

    /**
     * The words of a refusal, as an admin reads them on the run's line: what it says, then what it says of
     * each field.
     *
     * @param  Refusal  $refusal  The refusal.
     */
    private static function wordsOf(Refusal $refusal): string
    {
        $words = [$refusal->message];
        foreach ($refusal->fields as $why) {
            if (! in_array($why, $words, true)) {
                $words[] = $why;
            }
        }

        return implode(' ', $words);
    }
}
