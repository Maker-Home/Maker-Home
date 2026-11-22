{{--
    What a registration lets its holder into, on the admins' page of an event people register for here
    (admin/events/show.blade.php, EVT-34): the doors by name, the tools by name each with whether it
    waits for an instructor, under the doors each one kept unlocked by itself and for how long (EVT-39),
    the window around each meeting, and whether outside doors wait, every word
    from $event->access as readEvent answered it (App\Support\Admin\EventAccessWords), and under
    them that a registration with no door or tool named opens nothing. Edit access, in the card's head,
    opens its form in a modal (admin/events/access.blade.php), whose save redraws this card in place,
    with every part whose form carries the event's version tag (ShowEvent::ACCESS_SAVED). It is drawn disabled with the kit's sentence for an admin who may not manage
    events ($mayManage), and with its own sentence on a canceled event. The card is the part #eventAccess.
--}}
@use('App\Support\Admin\EventAccessWords')
@php
    $accessTools = EventAccessWords::tools($event->access);
    $accessUnlocks = EventAccessWords::unlocks($event->access);
    $accessCanceled = $event->cancellation !== null;
@endphp
<section id="eventAccess" data-mh-part class="card mt-3" aria-labelledby="eventAccessTitle" data-testid="eventAccess">
    <div class="card-header">
        <h2 class="card-title" id="eventAccessTitle">Access</h2>
        <div class="card-actions">
            <x-permitted-action :when="$mayManage && ! $accessCanceled" label="Edit access" testid="editAccess" small :words="$mayManage ? EventAccessWords::CANCELED : \App\Support\Kit\NoPermission::WORDS">
                <a class="btn btn-outline-primary btn-sm" href="{{ route('admin.events.access', ['eventId' => $event->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Events\ShowEvent::ACCESS_SAVED }}" data-testid="editAccess">Edit access</a>
            </x-permitted-action>
        </div>
    </div>
    <div class="card-body">
        <dl class="mb-2">
            <dt>Doors</dt>
            <dd data-testid="accessDoors">{{ EventAccessWords::doors($event->access) }}@if ($accessUnlocks !== [])
                <ul class="list-unstyled mb-0" data-testid="accessUnlocks">
                    @foreach ($accessUnlocks as $accessUnlock)
                        <li>{{ $accessUnlock }}</li>
                    @endforeach
                </ul>
            @endif</dd>
            <dt>Tools</dt>
            <dd data-testid="accessTools">
                @if ($accessTools === [])
                    {{ EventAccessWords::NONE }}
                @else
                    <ul class="list-unstyled mb-0">
                        @foreach ($accessTools as $accessTool)
                            <li>{{ $accessTool }}</li>
                        @endforeach
                    </ul>
                @endif
            </dd>
            <dt>Window</dt>
            <dd data-testid="accessWindow">{{ EventAccessWords::window($event->access) }}</dd>
            <dt>Outside doors</dt>
            <dd data-testid="accessOutsideDoors">{{ EventAccessWords::outsideDoors($event->access->instructorFirstAtOutsideDoors) }}</dd>
        </dl>
        <p class="text-secondary mb-0">{{ EventAccessWords::NOTHING_OPENS }}</p>
    </div>
</section>
