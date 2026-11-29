{{--
    The catalogue of notifications (App\Http\Controllers\Admin\Notifications\ShowNotifications), a page at
    a time, as a table that stacks on a phone. A notification and the event that triggers it are named in
    words, as the notification's own page names them, and never by their keys. Each opens the
    notification's page with the list's address ($from), so the page steps through the list.
--}}
@php
    use App\Support\Admin\IntegrationWords;
    use App\Support\Admin\Words;

    // Dotted parts in words, each but the first in small letters: `security.passwordChanged` reads
    // "Security: password changed" as a title, and `password.changed` "Password changed" as a trigger.
    $spoken = static fn (string $key, string $between): string => ucfirst(implode($between, array_map(
        static fn (string $part): string => mb_strtolower(Words::of($part)),
        explode('.', $key),
    )));
    $title = static fn (string $key): string => $spoken($key, ': ');
    $trigger = static fn (mixed $hook): string => $hook === null ? '—' : $spoken(is_string($hook) ? $hook : $hook->value, ' ');
@endphp
<x-layouts.admin title="Notifications">
    <x-page-header title="Notifications">The messages the system sends by itself: who gets each one, how, and when.</x-page-header>

    <section id="notificationsList" data-mh-part class="card" aria-labelledby="notificationsTitle">
        <div class="card-header"><h2 class="card-title" id="notificationsTitle">All notifications</h2></div>
        @if ($notifications === [])
            <x-empty testid="noNotifications">There are no notifications.</x-empty>
        @else
            <x-table label="Notifications" :headings="['Notification', 'Sent when', 'Recipients', 'Sent by', 'When', 'People can turn it off']" data-testid="notifications">
                @foreach ($notifications as $notification)
                    <tr data-testid="notification">
                        <td><a href="{{ route('admin.notifications.show', ['notificationKey' => $notification->key, ...$from]) }}">{{ $title($notification->key) }}</a></td>
                        <td>{{ $trigger($notification->hook) }}</td>
                        <td>{{ IntegrationWords::audience($notification->audience) }}</td>
                        <td>{{ implode(', ', array_map(IntegrationWords::channel(...), $notification->channels)) }}</td>
                        <td>{{ IntegrationWords::timing($notification->timing) }}</td>
                        <td>{{ $notification->canBeTurnedOff ? 'Yes' : 'No' }}</td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <div class="card-footer">
            <x-admin.pager :list="$listPage" target="notificationsList" :first="$firstPage" :previous="$previousPage" :next="$nextPage" label="Pages of the notifications" />
        </div>
    </section>
</x-layouts.admin>
