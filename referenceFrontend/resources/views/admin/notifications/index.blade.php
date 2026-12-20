{{--
    The catalogue of notifications (App\Http\Controllers\Admin\Notifications\ShowNotifications), a page at
    a time, as a table that stacks on a phone. A notification and the session that triggers it are named in
    words, as the notification's own page names them, and never by their keys. Each opens the
    notification's page with the list's address ($from), so the page steps through the list.
--}}
@php
    use App\Support\Admin\IntegrationWords;
    use App\Support\Admin\NotificationGroupSwitch;
    use App\Support\Admin\RecordTags;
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

    <section id="notificationGroups" data-mh-part class="card mb-3" aria-labelledby="notificationGroupsTitle">
        <div class="card-header"><h2 class="card-title" id="notificationGroupsTitle">Groups</h2></div>
        <x-table label="Groups of notifications" :headings="['Group', 'Status', 'Actions']" actions data-testid="notificationGroupRows">
            @foreach ($groups as $switch)
                @php
                    $name = NotificationGroupSwitch::title($switch->group);
                    $on = $switch->isOn();
                    $cursor = request()->query('cursor');
                @endphp
                <tr data-testid="notificationGroup">
                    <td>{{ $name }}</td>
                    <td data-testid="notificationGroupState">
                        @if ($on === true)
                            <x-status tone="success">On</x-status>
                        @elseif ($on === false)
                            <x-status tone="warning">{{ NotificationGroupSwitch::OFF_LINE }}</x-status>
                        @else
                            <span class="text-secondary">—</span>
                        @endif
                    </td>
                    <td>
                        @if ($on === true)
                            <x-permitted-action operation="setSetting" label="Disable" :testid="'groupOff-'.$switch->group->value" small>
                                <x-confirm-action :id="'groupOff'.$switch->group->value" :testid="'groupOff-'.$switch->group->value" label="Disable" :title="'Disable '.mb_strtolower($name).' notifications?'" confirm="Disable" small level="3"
                                                  :action="route('admin.notificationGroups.switch', ['group' => $switch->group->value])" :target="\App\Http\Controllers\Admin\Notifications\ShowNotifications::GROUPS" :etag="RecordTags::forForm(request(), null, $switch->setting?->etag)">
                                    <x-slot:fields>
                                        <input type="hidden" name="{{ \App\Http\Controllers\Admin\Notifications\SwitchNotificationGroup::ON }}" value="0">
                                        @if (is_string($cursor))<input type="hidden" name="cursor" value="{{ $cursor }}">@endif
                                    </x-slot:fields>
                                    <p>Nothing in this group is sent to anyone until it is enabled again.</p>
                                    <p class="mb-0 text-secondary">You will be asked to confirm it is you.</p>
                                </x-confirm-action>
                            </x-permitted-action>
                        @else
                            <x-permitted-action operation="setSetting" :when="$on === false" label="Enable" :testid="'groupOn-'.$switch->group->value" small>
                                <form method="post" action="{{ route('admin.notificationGroups.switch', ['group' => $switch->group->value]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\Notifications\ShowNotifications::GROUPS }}" data-testid="groupOn-{{ $switch->group->value }}">
                                    @csrf
                                    <x-record-tag :etag="RecordTags::forForm(request(), null, $switch->setting?->etag)" />
                                    <input type="hidden" name="{{ \App\Http\Controllers\Admin\Notifications\SwitchNotificationGroup::ON }}" value="1">
                                    @if (is_string($cursor))<input type="hidden" name="cursor" value="{{ $cursor }}">@endif
                                    <x-button small :of="$name">Enable</x-button>
                                </form>
                            </x-permitted-action>
                        @endif
                    </td>
                </tr>
            @endforeach
        </x-table>
    </section>

    <section id="notificationsList" data-mh-part class="card" aria-labelledby="notificationsTitle">
        <div class="card-header"><h2 class="card-title" id="notificationsTitle">All notifications</h2></div>
        @if ($notifications === [])
            <x-empty testid="noNotifications">There are no notifications.</x-empty>
        @else
            <x-table label="Notifications" :headings="['Notification', 'Group', 'Sent when', 'Recipients', 'Sent by', 'When', 'People can turn it off']" data-testid="notifications">
                @foreach ($notifications as $notification)
                    <tr data-testid="notification">
                        <td><a href="{{ route('admin.notifications.show', ['notificationKey' => $notification->key, ...$from]) }}">{{ $title($notification->key) }}</a></td>
                        <td>{{ NotificationGroupSwitch::groupLine($notification->group, $notification->alwaysSent) }}</td>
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
            <x-pager :list="$listPage" target="notificationsList" :first="$firstPage" :previous="$previousPage" :next="$nextPage" label="Pages of the notifications" />
        </div>
    </section>
</x-layouts.admin>
