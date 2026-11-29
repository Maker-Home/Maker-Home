<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Broadcasts;

use App\ApiClient\ApiClient;
use App\ApiClient\BroadcastChannel;
use App\ApiClient\BroadcastPreview;
use App\ApiClient\PreviewBroadcastRequest;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\Lists\OpenedFrom;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/broadcasts/{broadcastId}/previews`: Preview on a broadcast's page (docs/design.md MSG-4, previewBroadcast):
 * for each channel, the message as it will arrive from the saved versions and how many it goes to now.
 * It previews the saved text, not what is typed and not saved, as its line in More says. Nothing is sent and
 * nothing is stored. The preview is kept for the page, which draws it in its section Preview after the form;
 * a refusal is said under the page's head. The page keeps the place it was opened from.
 */
final readonly class PreviewBroadcast
{
    /** The form's name on its page. */
    public const string FORM = 'preview';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes on a refusal.
     * @param  UrlGenerator  $urls  The page's address.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Preview it.
     *
     * @param  Request  $request  The press.
     * @param  string  $broadcastId  The broadcast's id, from the path.
     */
    public function __invoke(Request $request, string $broadcastId): RedirectResponse
    {
        $page = $this->urls->route('admin.broadcasts.show', ['broadcastId' => $broadcastId, ...OpenedFrom::kept($request)]);
        $preview = $this->api->previewBroadcast($broadcastId, new PreviewBroadcastRequest);
        if (! $preview instanceof BroadcastPreview) {
            return $this->outcome->refused($request, $preview, 'previewBroadcast', self::FORM, $page);
        }
        $kept = ['channels' => ''];
        $channels = [];
        foreach ($preview->messages as $message) {
            $channel = $message->channel instanceof BroadcastChannel ? $message->channel->value : $message->channel;
            $channels[] = $channel;
            $kept[$channel.'.subject'] = $message->subject;
            $kept[$channel.'.body'] = $message->body;
            $kept[$channel.'.recipients'] = (string) $message->recipients;
        }
        $kept['channels'] = implode(' ', $channels);
        $this->outcome->keep(ShowBroadcast::PREVIEW_KEPT, $kept);

        return $this->outcome->showKept($page.'#broadcastPreviewSection');
    }

    /**
     * The preview kept for the page, a message for each channel, in the server's order.
     *
     * @param  ?array<string, string|null>  $kept  What {@see __invoke()} kept; null for none.
     * @return ?list<array{channel: string, subject: ?string, body: ?string, recipients: int}> Null for none.
     */
    public static function shown(?array $kept): ?array
    {
        if ($kept === null || ! is_string($kept['channels'] ?? null)) {
            return null;
        }
        $messages = [];
        foreach (array_filter(explode(' ', $kept['channels'])) as $channel) {
            $messages[] = [
                'channel' => $channel,
                'subject' => $kept[$channel.'.subject'] ?? null,
                'body' => $kept[$channel.'.body'] ?? null,
                'recipients' => (int) ($kept[$channel.'.recipients'] ?? '0'),
            ];
        }

        return $messages;
    }
}
