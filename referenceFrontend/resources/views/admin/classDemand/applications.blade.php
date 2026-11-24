{{--
    The Applications tab of Class demand (App\Http\Controllers\Admin\ClassDemand\ShowApplications, EVT-41):
    each open instructor application ($listed, paged by the API's cursor), narrowed to one course where
    $courseId names it, each row its own anchor (`application-` and its id). Its course, to the course's
    page where $courseLinks has its address (ClassDemandLinks), plain words where not; the person, to their page, as the server names
    them, or nothing; what they know; and when they applied. Accept asks first behind the confirm box;
    Decline asks the reason behind it. Each form sends its row's key ($keys). Both are drawn disabled for a
    person who may not make its call (acceptInstructorApplication, declineInstructorApplication). The list is the part #applicationsList, which
    Accept and Decline redraw in place, with a refusal at its top.
--}}
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.admin title="Class demand">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    @include('admin.classDemand.head')

    <x-tab-panel>
        @include('admin.shared.done')
        <x-card title="Applications" id="applicationsTitle" part="applicationsList" flush testid="applications">
            @include('admin.classDemand.rowRefusal')
            @if ($courseId !== null)
                <div class="card-body pb-0"><a href="{{ route('admin.classDemand.applications') }}" data-mh-target="applicationsList" data-testid="everyCourse">Show every course</a></div>
            @endif
            @if ($listed->items === [])
                <x-empty icon="inbox" testid="noApplications">No open applications.</x-empty>
            @else
                <x-table label="Open instructor applications" :headings="['Course', 'Person', 'What they know', 'Applied', 'Actions']" actions>
                    @foreach ($listed->items as $application)
                        <tr id="application-{{ $application->id }}" data-testid="applicationRow">
                            <td>
                                @if (isset($courseLinks[$application->course->id]))
                                    <a href="{{ $courseLinks[$application->course->id] }}">{{ $application->course->name }}</a>
                                @else
                                    {{ $application->course->name }}
                                @endif
                            </td>
                            <td>
                                @if ($application->person !== null)
                                    <a href="{{ route('admin.people.show', ['personId' => $application->person->id]) }}">{{ $application->person->name }}</a>
                                @endif
                            </td>
                            <td>{{ $application->note }}</td>
                            <td><x-moment :at="$application->createdAt" /></td>
                            <td>
                                <div class="btn-list flex-nowrap">
                                    <x-permitted-action operation="acceptInstructorApplication" label="Accept" testid="accept" small>
                                        <x-confirm-action :id="'accept-'.$application->id" testid="accept" label="Accept" small tone="primary" title="Accept this application?" confirm="Accept"
                                                          :action="route('admin.classDemand.applications.acceptance', ['instructorApplicationId' => $application->id])" target="applicationsList" :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\ClassDemand\AcceptApplication::form($application->id), $application->etag)">
                                            <x-slot:fields><input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $keys[$application->id]['accept'] }}"></x-slot:fields>
                                            <p class="mb-0">{{ $application->person?->name ?? 'This person' }} becomes an instructor of {{ $application->course->name }}.</p>
                                        </x-confirm-action>
                                    </x-permitted-action>
                                    <x-permitted-action operation="declineInstructorApplication" label="Decline" testid="decline" small>
                                        <x-confirm-action :id="'decline-'.$application->id" testid="decline" label="Decline" small title="Decline this application?" confirm="Decline"
                                                          :action="route('admin.classDemand.applications.decline', ['instructorApplicationId' => $application->id])" target="applicationsList" :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\ClassDemand\DeclineApplication::form($application->id), $application->etag)">
                                            <x-slot:fields><input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $keys[$application->id]['decline'] }}"></x-slot:fields>
                                            <div class="mb-0">
                                                <label class="form-label required" for="decline-{{ $application->id }}-reason">Reason</label>
                                                <textarea class="form-control" id="decline-{{ $application->id }}-reason" name="reason" rows="3" required></textarea>
                                            </div>
                                        </x-confirm-action>
                                    </x-permitted-action>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-admin.pager target="applicationsList" :cursor="$listed->nextCursor" :filters="['courseId']" label="Pages of the applications" footer />
        </x-card>
    </x-tab-panel>
</x-layouts.admin>
