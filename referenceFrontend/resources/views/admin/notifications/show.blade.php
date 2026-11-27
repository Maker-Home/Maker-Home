{{--
    One notification (App\Http\Controllers\Admin\Notifications\ShowNotification): what it is, its long and
    its short version read-only, each with the channels that carry it, its shared places, and a test of
    each version sent to the person alone. It is a detail page: what the notification is, and the test,
    stand in the side column, which comes first on a phone; the text is the main column. The notification
    and its trigger are named in words, as the catalogue names them; its key is shown once, under what it
    is, as the name it is found by. A shared place names its chat service by the plugin's name where the
    person may list them ($transports), and as a chat service otherwise.

    Edit in the page's head opens the one form that changes the text and the places
    (admin.notifications.edit, with its previews) in a modal; its save redraws the text's card
    (ShowNotification::WORDING). A test acts in place and redraws its card (ShowNotification::TEST), with a
    refusal of it drawn there ($testRefusal). Edit and each test are drawn disabled where the person may
    not make its call (changeNotification or previewNotification, sendNotificationTest).
--}}
@php
    use App\ApiClient\WordingVersion;
    use App\Support\Admin\IntegrationWords;
    use App\Support\Admin\NotificationVersions;
    // Each version the notification has: its wording as saved, the subject only in the long one.
    $versions = [];
    if ($notification->longVersion !== null) {
        $versions[] = ['version' => WordingVersion::Long, 'subject' => $notification->longVersion->subject, 'body' => $notification->longVersion->body, 'channels' => $notification->longVersion->channels];
    }
    if ($notification->shortVersion !== null) {
        $versions[] = ['version' => WordingVersion::Short, 'subject' => null, 'body' => $notification->shortVersion->body, 'channels' => $notification->shortVersion->channels];
    }
    $places = $notification->sharedPlaces;
    $placeName = static function (string $pluginId) use ($transports): string {
        foreach ($transports ?? [] as $transport) {
            if ($transport->id === $pluginId) {
                return $transport->name;
            }
        }

        return 'A chat service';
    };
    // Dotted parts in words, each but the first in small letters, as the catalogue writes them.
    $spoken = static fn (string $key, string $between): string => ucfirst(implode($between, array_map(
        static fn (string $part): string => mb_strtolower(\App\Support\Admin\Words::of($part)),
        explode('.', $key),
    )));
    $title = $spoken($notification->key, ': ');
    $trigger = $notification->hook === null ? '—' : $spoken(is_string($notification->hook) ? $notification->hook : $notification->hook->value, ' ');
@endphp
<x-layouts.admin :title="$title">
    <x-page-header :title="$title" :back="route('admin.notifications')" back-label="Notifications">
        <x-slot:actions>
            <x-button variant="primary" :href="route('admin.notifications.edit', ['notificationKey' => $notification->key])" modal :target="\App\Http\Controllers\Admin\Notifications\ShowNotification::WORDING" operation="changeNotification|previewNotification" testid="editText">Edit</x-button>
        </x-slot:actions>
    </x-page-header>


    <x-split>
        <x-slot:side>
            <section class="card" aria-labelledby="definitionTitle">
                <div class="card-header"><h2 class="card-title" id="definitionTitle">What it is</h2></div>
                <div class="card-body">
                    <dl class="row mb-0" data-testid="definition">
                        <dt class="col-sm-5">Sent when</dt>
                        <dd class="col-sm-7">{{ $trigger }}</dd>
                        <dt class="col-sm-5">Recipients</dt>
                        <dd class="col-sm-7">{{ IntegrationWords::audience($notification->audience) }}</dd>
                        <dt class="col-sm-5">Sent by</dt>
                        <dd class="col-sm-7">{{ implode(', ', array_map(IntegrationWords::channel(...), $notification->channels)) }}</dd>
                        <dt class="col-sm-5">When it is sent</dt>
                        <dd class="col-sm-7">{{ IntegrationWords::timing($notification->timing) }}</dd>
                        <dt class="col-sm-5">People can turn it off</dt>
                        <dd class="col-sm-7">{{ $notification->canBeTurnedOff ? 'Yes' : 'No' }}</dd>
                        <dt class="col-sm-5">Key</dt>
                        <dd class="col-sm-7"><code>{{ $notification->key }}</code></dd>
                    </dl>
                </div>
            </section>

            @if ($versions !== [])
                <section class="card mt-3" id="notificationTest" data-mh-part aria-labelledby="testTitle">
                    <div class="card-header"><h2 class="card-title" id="testTitle">Send yourself a test</h2></div>
                    <div class="card-body">
                        @if ($testRefusal !== null)
                            <x-refusal :refusal="$testRefusal" />
                        @endif
                        <p class="text-secondary">Only you get it. It uses the saved text and is marked as a test.</p>
                        <div class="btn-list">
                            @foreach ($versions as $shown)
                                <form method="post" action="{{ route('admin.notifications.test', ['notificationKey' => $notification->key]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\Notifications\ShowNotification::TEST }}" data-testid="testForm">
                                    @csrf
                                    <input type="hidden" name="version" value="{{ $shown['version']->value }}">
                                    <input type="hidden" name="idempotencyKey" value="{{ $testKeys[$shown['version']->value] }}">
                                    <x-permitted-action operation="sendNotificationTest" :label="'Send a test of the '.mb_strtolower(NotificationVersions::name($shown['version']))" :testid="'sendTest-'.$shown['version']->value">
                                        <button type="submit" class="btn btn-outline-secondary" data-testid="sendTest-{{ $shown['version']->value }}">Send a test of the {{ mb_strtolower(NotificationVersions::name($shown['version'])) }}</button>
                                    </x-permitted-action>
                                </form>
                            @endforeach
                        </div>
                    </div>
                </section>
            @endif
        </x-slot:side>

        <x-card title="Text" id="wordingTitle" part="notificationWording" testid="wordingRead">
            @foreach ($versions as $shown)
                <section class="mb-4" data-testid="version">
                    <h3 class="h4">{{ NotificationVersions::name($shown['version']) }}</h3>
                    <p class="text-secondary">{{ NotificationVersions::carriedBy($shown['channels']) }}</p>
                    <dl class="mb-0">
                        @if ($shown['version'] === WordingVersion::Long)
                            <dt>Subject</dt>
                            <dd data-testid="subject">{{ $shown['subject'] ?? '' }}</dd>
                        @endif
                        <dt>Message</dt>
                        <dd class="mb-0"><pre class="mb-0" tabindex="0" data-testid="body">{{ $shown['body'] }}</pre></dd>
                    </dl>
                </section>
            @endforeach
            @if ($showPlaces)
                <section data-testid="sharedPlaces">
                    <h3 class="h4">Chat channels it is sent to</h3>
                    @if ($places === [])
                        <p class="text-secondary mb-0">None.</p>
                    @else
                        <ul class="mb-0 ps-3">
                            @foreach ($places as $savedPlace)
                                <li data-testid="sharedPlace">{{ $placeName($savedPlace->pluginId) }}: {{ $savedPlace->place }}</li>
                            @endforeach
                        </ul>
                    @endif
                </section>
            @endif
        </x-card>
    </x-split>
</x-layouts.admin>
