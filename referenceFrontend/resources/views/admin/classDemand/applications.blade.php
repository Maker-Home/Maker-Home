{{--
    The Applications tab of Class demand (App\Http\Controllers\Admin\ClassDemand\ShowApplications, EVT-41):
    the instructor applications ($listed, paged by the API's cursor), under the list's bar (<x-list-bar>,
    $bar: Views with Open, Course, Status, Apply and Clear all, App\Http\Controllers\Admin\ClassDemand\ApplicationsList),
    which with the pager redraws the bar and the list in place ($kept, the list's filters), each row its own anchor (`application-` and its id). Its course, to the course's
    page where $courseLinks has its address (ClassDemandLinks), plain words where not; the person, to their page, as the server names
    them, or nothing; what they know; and when they applied. Accept asks first behind the confirm box;
    Decline asks the reason behind it. Each form sends its row's key ($keys). Both are drawn disabled for a
    person who may not make its call (acceptInstructorApplication, declineInstructorApplication), and only an
    open application has them: one decided says its status in their place. The list is the part #applicationsList, which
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
        <x-list-bar :bar="$bar" label="Applications" class="mb-3" />
        <x-list-bar.results>
            <x-card title="Applications" id="applicationsTitle" part="applicationsList" flush testid="applications">
                @include('admin.classDemand.rowRefusal')
                @if ($listed->items === [])
                    <x-empty icon="inbox" testid="noApplications">{{ $filtered ? 'No application is in this list.' : 'No applications yet.' }}</x-empty>
                @else
                    <x-table label="Instructor applications" :headings="['Course', 'Person', 'What they know', 'Applied', 'Actions']" actions>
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
                                        <x-person-link :id="$application->person->id" :name="$application->person->name" />
                                    @endif
                                </td>
                                <td>{{ $application->note }}</td>
                                <td><x-moment :at="$application->createdAt" /></td>
                                <td>
                                    @if ($application->status->value === 'open')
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
                                    @else
                                        <span class="text-secondary" data-testid="rowStatus">{{ \App\Support\Admin\Words::of($application->status) }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
                <x-admin.pager :target="\App\Support\Admin\Lists\ListBar::TARGET" :list="$listed" :cursor="$listed->nextCursor" :filters="array_keys($kept)" label="Pages of the applications" footer />
            </x-card>
        </x-list-bar.results>
    </x-tab-panel>
</x-layouts.admin>
