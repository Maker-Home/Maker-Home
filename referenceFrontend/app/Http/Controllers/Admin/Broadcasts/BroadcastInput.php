<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Broadcasts;

use App\ApiClient\ApiPool;
use App\ApiClient\Broadcast;
use App\ApiClient\BroadcastChannel;
use App\ApiClient\BroadcastLongVersionInput;
use App\ApiClient\BroadcastShortVersionInput;
use App\ApiClient\ChangeBroadcastRequest;
use App\ApiClient\CreateBroadcastRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Reference;
use App\ApiClient\ReferenceList;
use App\ApiClient\Refusal;
use App\ApiClient\TransportDestinationInput;
use App\Support\Admin\FormInput;
use App\Support\Api\WholeList;
use Illuminate\Http\Request;

/**
 * What the broadcast form sent, as the operations take it (MSG-4).
 *
 * The channels ticked are each a box of their own, so the page's script can show the chat rows for one box;
 * a version is sent as null where every field of it is empty; the mailing lists ticked are sent only where
 * the form drew the boxes, so a person who may not see the lists changes none; and a chat channel's row
 * left empty is left out, one half filled sent as it is, for the API to say what is missing. The whole
 * broadcast is sent each time: a draft is one admin's work until it is sent. What was sent is written as
 * one text, as a draft's page writes the broadcast it drew, so a form sent as it was drawn changes nothing.
 */
final readonly class BroadcastInput
{
    /** The field that says the form drew the boxes of the mailing lists. */
    public const string LISTS_SHOWN = 'listsShown';

    /**
     * @param  string  $name  The name typed.
     * @param  list<BroadcastChannel>  $channels  The channels ticked, in their fixed order.
     * @param  ?BroadcastLongVersionInput  $longVersion  The long version; null where it is empty.
     * @param  ?BroadcastShortVersionInput  $shortVersion  The short version; null where it is empty.
     * @param  ?list<string>  $lists  The ids of the lists ticked; null where the form drew no boxes.
     * @param  array<int|string, array{pluginId: string, destination: string}>  $destinations  The chat channels' rows
     *                                                                                         filled in, by their row.
     */
    public function __construct(
        public string $name,
        public array $channels,
        public ?BroadcastLongVersionInput $longVersion,
        public ?BroadcastShortVersionInput $shortVersion,
        public ?array $lists,
        public array $destinations,
    ) {}

    /**
     * The form as it was sent.
     */
    public static function fromRequest(Request $request): self
    {
        $ticked = FormInput::group($request, 'channels');
        $channels = array_values(array_filter(BroadcastChannel::cases(), static fn (BroadcastChannel $channel): bool => ($ticked[$channel->value] ?? null) === '1'));
        $long = FormInput::group($request, 'longVersion');
        $subject = is_string($long['subject'] ?? null) ? $long['subject'] : '';
        $body = is_string($long['body'] ?? null) ? $long['body'] : '';
        $short = FormInput::group($request, 'shortVersion');
        $shortBody = is_string($short['body'] ?? null) ? $short['body'] : '';
        $lists = FormInput::ticked($request, self::LISTS_SHOWN)
            ? array_values(array_unique(array_filter(FormInput::values($request, 'lists'), static fn (string $id): bool => $id !== '')))
            : null;

        return new self(
            FormInput::text($request, 'name'),
            $channels,
            trim($subject) === '' && trim($body) === '' ? null : new BroadcastLongVersionInput($subject, $body),
            trim($shortBody) === '' ? null : new BroadcastShortVersionInput($shortBody),
            $lists,
            self::rowsSent(FormInput::group($request, 'destinations')),
        );
    }

    /**
     * The body of createBroadcast.
     */
    public function toCreate(): CreateBroadcastRequest
    {
        return new CreateBroadcastRequest(
            $this->name,
            $this->channels,
            $this->longVersion ?? Omitted::Field,
            $this->shortVersion ?? Omitted::Field,
            $this->lists ?? Omitted::Field,
            $this->destinations(),
        );
    }

    /**
     * The body of changeBroadcast: the broadcast whole, with a version left empty cleared, and the lists only
     * where the form drew them.
     */
    public function toChange(): ChangeBroadcastRequest
    {
        return new ChangeBroadcastRequest(
            $this->name,
            $this->channels,
            $this->longVersion,
            $this->shortVersion,
            $this->lists ?? Omitted::Field,
            $this->destinations(),
        );
    }

    /**
     * The rows of the form each chat channel sent came from, in the order sent.
     *
     * @return list<int|string>
     */
    public function destinationRows(): array
    {
        return array_keys($this->destinations);
    }

    /**
     * What was sent, written as one text to compare with what a draft's page drew: the name, the channels,
     * each version's text with its line breaks as one, since a browser sends a text area's breaks as two
     * characters, the lists in one order, where the form drew them, and the chat channels.
     */
    public function written(): string
    {
        return self::write($this->name, array_map(static fn (BroadcastChannel $channel): string => $channel->value, $this->channels),
            $this->longVersion === null ? null : [$this->longVersion->subject, $this->longVersion->body], $this->shortVersion?->body, $this->lists,
            array_values(array_map(static fn (array $destination): array => [$destination['pluginId'], $destination['destination']], $this->destinations)));
    }

    /**
     * A broadcast as a draft's page draws it in its fields, written as one text to compare with what the form
     * sends.
     *
     * @param  Broadcast  $broadcast  The broadcast as read.
     * @param  list<Reference>  $lists  Every mailing list it goes to.
     * @param  bool  $listsShown  Whether the page drew the boxes of the mailing lists, so the form sends them.
     */
    public static function drawn(Broadcast $broadcast, array $lists, bool $listsShown): string
    {
        $channels = array_map(static fn (BroadcastChannel|string $channel): string => $channel instanceof BroadcastChannel ? $channel->value : $channel, $broadcast->channels);
        $destinations = [];
        foreach ($broadcast->destinations ?? [] as $destination) {
            $destinations[] = [trim($destination->pluginId), trim($destination->destination)];
        }

        return self::write($broadcast->name, $channels, $broadcast->longVersion === null ? null : [$broadcast->longVersion->subject, $broadcast->longVersion->body],
            $broadcast->shortVersion?->body, $listsShown ? array_map(static fn (Reference $list): string => $list->id, $lists) : null, $destinations);
    }

    /**
     * The fields written as one text.
     *
     * @param  string  $name  The name.
     * @param  list<string>  $channels  The channels, by value.
     * @param  ?array{0: string, 1: string}  $long  The long version's subject and body; null where it is not written.
     * @param  ?string  $short  The short version's body; null where it is not written.
     * @param  ?list<string>  $lists  The mailing lists' ids; null where the form does not send them.
     * @param  list<array{0: string, 1: string}>  $destinations  Each chat channel's plugin and destination.
     */
    private static function write(string $name, array $channels, ?array $long, ?string $short, ?array $lists, array $destinations): string
    {
        $breaks = static fn (string $text): string => str_replace("\r\n", "\n", $text);
        sort($channels);
        if ($lists !== null) {
            sort($lists);
        }

        return json_encode([$name, $channels, $long === null ? null : array_map($breaks, $long), $short === null ? null : $breaks($short), $lists, $destinations], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /**
     * The chat channels sent, in the order of the form's rows.
     *
     * @return list<TransportDestinationInput>
     */
    private function destinations(): array
    {
        return array_values(array_map(static fn (array $destination): TransportDestinationInput => new TransportDestinationInput($destination['pluginId'], $destination['destination']), $this->destinations));
    }

    /**
     * The chat channels' rows the form sent that are not left empty, each by its row of the form.
     *
     * @param  array<array-key, mixed>  $sent  The form's `destinations`: a list of `pluginId` and `destination` texts.
     * @return array<int|string, array{pluginId: string, destination: string}>
     */
    private static function rowsSent(array $sent): array
    {
        $destinations = [];
        foreach ($sent as $index => $row) {
            if (! is_array($row)) {
                continue;
            }
            $pluginId = is_string($row['pluginId'] ?? null) ? trim($row['pluginId']) : '';
            $destination = is_string($row['destination'] ?? null) ? trim($row['destination']) : '';
            if ($pluginId !== '' || $destination !== '') {
                $destinations[$index] = ['pluginId' => $pluginId, 'destination' => $destination];
            }
        }

        return $destinations;
    }

    /**
     * Every mailing list a broadcast goes to, in the order they were chosen: the first page its read includes and each
     * page after it, since its form draws and sends them whole; none where the read gave no such include.
     *
     * @param  ApiPool  $pool  Reads a later page.
     * @param  Broadcast  $broadcast  The broadcast, read with `mailingLists`.
     * @return list<Reference>|Refusal
     */
    public static function lists(ApiPool $pool, Broadcast $broadcast): array|Refusal
    {
        $first = $broadcast->included?->mailingLists;

        return $first === null ? [] : WholeList::after($first, static fn (string $cursor): ReferenceList|Refusal => $pool->listBroadcastMailingLists($broadcast->id, $cursor)->answer(), static fn (ReferenceList $page): array => [$page->items, $page->nextCursor]);
    }
}
