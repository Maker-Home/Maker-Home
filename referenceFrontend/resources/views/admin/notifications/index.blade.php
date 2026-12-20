{{--
    The catalogue of notifications (App\Http\Controllers\Admin\Notifications\ShowNotifications), a page at
    a time, as a table that stacks on a phone. A notification and the session that triggers it are named in
    words, as the notification's own page names them, and never by their keys, each with its group and its
    status for the organization: On, Off, or Always on. Each opens the notification's page with the list's
    address ($from), so the page steps through the list. Above it, the Groups card: each group's state as
    its notifications read ($groups, App\Support\Admin\NotificationGroupSwitch), with Enable all where some
    are off and Disable all, behind an "are you sure", where some are on, each drawn disabled with the kit's
    words where the person may not make its call, and each redrawing the groups and the list in place.
--}}
@php
    use App\Support\Admin\IntegrationWords;
    use App\Support\Admin\NotificationGroupSwitch;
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
                    $status = $switch->status();
                    $cursor = request()->query('cursor');
                @endphp
                <tr data-testid="notificationGroup">
                    <td>{{ $name }}</td>
                    <td data-testid="notificationGroupState">
                        @if ($status === null)
                            <span class="text-secondary">—</span>
                        @else
                            <x-status :tone="$status === NotificationGroupSwitch::ON ? 'success' : 'warning'">{{ $status }}</x-status>
                        @endif
                    </td>
                    <td>
                        <div class="btn-list">
                            @if ($switch->anyOff())
                                <x-permitted-action operation="enableNotificationGroup" label="Enable all" :testid="'groupOn-'.$switch->group->value" small>
                                    <form method="post" action="{{ route('admin.notificationGroups.enable', ['group' => $switch->group->value]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\Notifications\ShowNotifications::GROUPS_AND_LIST }}" data-testid="groupOn-{{ $switch->group->value }}">
                                        @csrf
                                        @if (is_string($cursor))<input type="hidden" name="cursor" value="{{ $cursor }}">@endif
                                        <x-button small :of="$name">Enable all</x-button>
                                    </form>
                                </x-permitted-action>
                            @endif
                            @if ($switch->anyOn())
                                <x-permitted-action operation="disableNotificationGroup" label="Disable all" :testid="'groupOff-'.$switch->group->value" small>
                                    <x-confirm-action :id="'groupOff'.$switch->group->value" :testid="'groupOff-'.$switch->group->value" label="Disable all" :title="'Disable all '.mb_strtolower($name).' notifications?'" confirm="Disable all" small level="3"
                                                      :action="route('admin.notificationGroups.disable', ['group' => $switch->group->value])" :target="\App\Http\Controllers\Admin\Notifications\ShowNotifications::GROUPS_AND_LIST">
                                        <x-slot:fields>@if (is_string($cursor))<input type="hidden" name="cursor" value="{{ $cursor }}">@endif</x-slot:fields>
                                        <p>Nothing in this group is sent to anyone until its notifications are enabled again.</p>
                                        <p class="mb-0 text-secondary">You will be asked to confirm it is you.</p>
                                    </x-confirm-action>
                                </x-permitted-action>
                            @endif
                        </div>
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
            <x-table label="Notifications" :headings="['Notification', 'Group', 'Status', 'Sent when', 'Recipients', 'Sent by', 'When', 'People can turn it off']" data-testid="notifications">
                @foreach ($notifications as $notification)
                    <tr data-testid="notification">
                        <td><a href="{{ route('admin.notifications.show', ['notificationKey' => $notification->key, ...$from]) }}">{{ $title($notification->key) }}</a></td>
                        <td>{{ NotificationGroupSwitch::groupName($notification->group) }}</td>
                        <td data-testid="notificationStatus">{{ NotificationGroupSwitch::statusOf($notification) }}</td>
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
