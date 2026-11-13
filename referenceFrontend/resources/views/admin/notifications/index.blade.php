{{--
    The catalogue of notifications (App\Http\Controllers\Admin\Notifications\ShowNotifications), a page at
    a time.
--}}
@php
    use App\Support\Admin\IntegrationWords;
@endphp
<x-layouts.admin title="Notifications">
    <div class="page-header d-print-none">
        <h1 class="page-title">Notifications</h1>
        <p class="text-secondary mb-0">Each notification, defined once: what triggers it, who is told, how and when.</p>
    </div>

    <section class="card" aria-labelledby="notificationsTitle">
        <div class="card-header"><h2 class="card-title" id="notificationsTitle">The catalogue</h2></div>
        @if ($notifications === [])
            <div class="card-body"><p class="mb-0" data-testid="noNotifications">The catalogue is empty.</p></div>
        @else
            <div class="table-responsive" tabindex="0" role="region" aria-label="The notifications, which scroll sideways on a narrow screen">
                <table class="table card-table table-vcenter" data-testid="notifications">
                    <thead>
                        <tr>
                            <th scope="col">Notification</th>
                            <th scope="col">Triggered by</th>
                            <th scope="col">Who is told</th>
                            <th scope="col">Channels</th>
                            <th scope="col">When</th>
                            <th scope="col">Can be turned off</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($notifications as $notification)
                            <tr data-testid="notification">
                                <td><a href="{{ route('admin.notifications.show', ['notificationKey' => $notification->key]) }}">{{ $notification->key }}</a></td>
                                <td>{{ $notification->hook === null ? 'Not a hook' : (is_string($notification->hook) ? $notification->hook : $notification->hook->value) }}</td>
                                <td>{{ IntegrationWords::audience($notification->audience) }}</td>
                                <td>{{ implode(', ', array_map(IntegrationWords::channel(...), $notification->channels)) }}</td>
                                <td>{{ IntegrationWords::timing($notification->timing) }}</td>
                                <td>{{ $notification->canBeTurnedOff ? 'Yes' : 'No' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        <div class="card-footer">
            <x-admin.pager :first="$firstPage" :next="$nextPage" label="Pages of the notifications" />
        </div>
    </section>
</x-layouts.admin>
