<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Broadcasts;

use App\ApiClient\BroadcastChannel;
use App\ApiClient\BroadcastLongVersionInput;
use App\ApiClient\BroadcastShortVersionInput;
use App\ApiClient\ChangeBroadcastRequest;
use App\ApiClient\CreateBroadcastRequest;
use App\ApiClient\Omitted;
use App\ApiClient\SharedPlaceInput;
use App\Support\Admin\FormInput;
use Illuminate\Http\Request;

/**
 * What the broadcast form sent (docs/design.md MSG-4), as the operations take it: the name; the channels
 * ticked, each a box of its own (`channels[email]`), so the page's script can show the chat rows for one
 * box; the long version's subject and body and the short version's body, each version sent as null where
 * every field of it is empty; the mailing lists ticked, sent only where the form drew the boxes
 * (`listsShown`), so a person who may not see the lists changes none; and the chat channels' rows, each
 * by its row of the form, a row left empty left out and a row half filled sent as it is, for the API to
 * say what is missing. The whole broadcast is sent each time: a draft is one admin's work until it is sent.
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
     * @param  array<int|string, array{pluginId: string, place: string}>  $places  The chat channels' rows
     *                                                                             filled in, by their row.
     */
    public function __construct(
        public string $name,
        public array $channels,
        public ?BroadcastLongVersionInput $longVersion,
        public ?BroadcastShortVersionInput $shortVersion,
        public ?array $lists,
        public array $places,
    ) {}

    /**
     * The form as it was sent.
     *
     * @param  Request  $request  The form.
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
            self::rowsSent(FormInput::group($request, 'places')),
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
            $this->sharedPlaces(),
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
            $this->sharedPlaces(),
        );
    }

    /**
     * The rows of the form each chat channel sent came from, in the order sent.
     *
     * @return list<int|string>
     */
    public function placeRows(): array
    {
        return array_keys($this->places);
    }

    /**
     * The chat channels sent, in the order of the form's rows.
     *
     * @return list<SharedPlaceInput>
     */
    private function sharedPlaces(): array
    {
        return array_values(array_map(static fn (array $place): SharedPlaceInput => new SharedPlaceInput($place['pluginId'], $place['place']), $this->places));
    }

    /**
     * The chat channels' rows the form sent that are not left empty, each by its row of the form.
     *
     * @param  array<array-key, mixed>  $sent  The form's `places`: a list of `pluginId` and `place` texts.
     * @return array<int|string, array{pluginId: string, place: string}>
     */
    private static function rowsSent(array $sent): array
    {
        $places = [];
        foreach ($sent as $index => $row) {
            if (! is_array($row)) {
                continue;
            }
            $pluginId = is_string($row['pluginId'] ?? null) ? trim($row['pluginId']) : '';
            $place = is_string($row['place'] ?? null) ? trim($row['place']) : '';
            if ($pluginId !== '' || $place !== '') {
                $places[$index] = ['pluginId' => $pluginId, 'place' => $place];
            }
        }

        return $places;
    }
}
