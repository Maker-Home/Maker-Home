{{--
    The new schedule's form (App\Http\Controllers\Admin\Reports\ShowCreateReportSchedule, REP-5): a form's
    own page (<x-modal-page>), which the list of schedules opens in a modal. The report, from those the
    person may run ($reports); one of their saved views ($views), or none; Daily, Weekly or Monthly; and
    a role ($roles) or a chat channel at a message transport in use ($transports) to send it to, the fields
    of the one not chosen hidden by public/assets/formFits.js. Where the person may not read the roles or
    the transports, that field is drawn disabled with the kit's sentence; a list the API refused is said
    so in place of its field. Making a schedule asks the person to confirm it is them.
    $idempotencyKey is the key the form sends, so a second press makes no second schedule.
--}}
@use('App\Http\Controllers\Admin\Reports\CreateReportSchedule')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Api\ShownRefusal')
@php
    $form = CreateReportSchedule::FORM;
    $refused = $faults->form === $form;
    $was = static function (string $field, string $default) use ($refused): string {
        $old = $refused ? old($field) : null;

        return is_string($old) ? $old : $default;
    };
    $reportKey = $was('reportKey', '');
    $viewId = $was('savedViewId', '');
    $roleId = $was('roleId', '');
    $pluginId = $was('pluginId', '');
    $reportNames = [];
    foreach (is_array($reports) ? $reports : [] as $report) {
        $reportNames[$report->key] = $report->name;
    }
    $fault = static fn (string $field): ?string => $faults->fieldFor($form, $field);
@endphp
<x-layouts.admin title="New schedule" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    @include('admin.shared.done')
    <x-modal-page title="New schedule" id="newSchedule" testid="scheduleForm" save="Create the schedule"
                  :back="route('admin.reports.schedules.index')" :action="route('admin.reports.schedules.store')"
                  :refusal="$faults->refusalFor($form)">
        <x-slot:line>Each send is the report for the day before. You are asked to confirm it is you.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <div class="mb-3">
            <label class="form-label required" for="schedule-reportKey">Report</label>
            @if ($reports instanceof ShownRefusal)
                <x-refusal :refusal="$reports" />
            @else
                <select @class(['form-select', 'is-invalid' => $fault('reportKey') !== null]) id="schedule-reportKey" name="reportKey" required>
                    <option value="" @selected($reportKey === '')>Choose a report</option>
                    @foreach ($reportNames as $key => $name)
                        <option value="{{ $key }}" @selected($reportKey === $key)>{{ $name }}</option>
                    @endforeach
                </select>
                @if ($fault('reportKey') !== null)
                    <div class="invalid-feedback">{{ $fault('reportKey') }}</div>
                @endif
            @endif
        </div>
        <div class="mb-3">
            <label class="form-label" for="schedule-savedViewId">Saved view</label>
            @if ($views instanceof ShownRefusal)
                <x-refusal :refusal="$views" />
            @else
                <select @class(['form-select', 'is-invalid' => $fault('savedViewId') !== null]) id="schedule-savedViewId" name="savedViewId" aria-describedby="schedule-savedViewId-hint">
                    <option value="" @selected($viewId === '')>None</option>
                    @foreach ($views as $view)
                        <option value="{{ $view->id }}" @selected($viewId === $view->id)>{{ ($reportNames[$view->reportKey] ?? $view->reportKey).': '.$view->name }}</option>
                    @endforeach
                </select>
                <div class="form-hint" id="schedule-savedViewId-hint">One of your views of the report chosen. Its filters and group are copied now, so changing the view later changes nothing sent.</div>
                @if ($fault('savedViewId') !== null)
                    <div class="invalid-feedback">{{ $fault('savedViewId') }}</div>
                @endif
            @endif
        </div>
        <x-choices name="frequency" id="schedule-frequency" label="Frequency" :value="$was('frequency', 'monthly')" :choices="['daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly']" class="mb-3" />
        @if ($fault('frequency') !== null)
            <div class="invalid-feedback d-block mb-3">{{ $fault('frequency') }}</div>
        @endif
        <x-choices name="sendTo" id="schedule-sendTo" label="Send to" :value="$was('sendTo', CreateReportSchedule::TO_ROLE)" :choices="[CreateReportSchedule::TO_ROLE => 'A role', CreateReportSchedule::TO_PLACE => 'A chat channel']" class="mb-3" />
        <div class="mb-3" data-mh-shown-when="sendTo:{{ CreateReportSchedule::TO_ROLE }}" data-testid="scheduleRole">
            <label class="form-label" for="schedule-roleId">Role</label>
            @if ($roles === null)
                <select class="form-select" id="schedule-roleId" disabled aria-describedby="schedule-roleId-hint" data-testid="scheduleRoleId">
                    <option value="">Choose a role</option>
                </select>
                <div class="form-hint" id="schedule-roleId-hint">{{ \App\Support\Kit\NoPermission::WORDS }}</div>
            @elseif ($roles instanceof ShownRefusal)
                <x-refusal :refusal="$roles" />
            @else
                <select @class(['form-select', 'is-invalid' => $fault('roleId') !== null]) id="schedule-roleId" name="roleId" aria-describedby="schedule-roleId-hint" data-testid="scheduleRoleId">
                    <option value="" @selected($roleId === '')>Choose a role</option>
                    @foreach ($roles as $role)
                        <option value="{{ $role->id }}" @selected($roleId === $role->id)>{{ $role->name }}</option>
                    @endforeach
                </select>
                <div class="form-hint" id="schedule-roleId-hint">Each person who holds the role when it is sent is sent the report.</div>
                @if ($fault('roleId') !== null)
                    <div class="invalid-feedback">{{ $fault('roleId') }}</div>
                @endif
            @endif
        </div>
        <div data-mh-shown-when="sendTo:{{ CreateReportSchedule::TO_PLACE }}" data-testid="schedulePlace">
            @if ($transports === null)
                <div class="mb-3">
                    <label class="form-label" for="schedule-pluginId">Chat service</label>
                    <select class="form-select" id="schedule-pluginId" disabled aria-describedby="schedule-pluginId-hint" data-testid="schedulePluginId"></select>
                    <div class="form-hint" id="schedule-pluginId-hint">{{ \App\Support\Kit\NoPermission::WORDS }}</div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="schedule-place">Channel</label>
                    <input type="text" class="form-control" id="schedule-place" disabled data-testid="scheduleChannel">
                </div>
            @elseif ($transports instanceof ShownRefusal)
                <x-refusal :refusal="$transports" />
            @elseif ($transports === [])
                <p class="text-secondary">No chat service that posts to a channel is in use.</p>
            @else
                @php($placeFault = $fault('place.place') ?? $fault('place.pluginId') ?? $fault('place'))
                <div class="mb-3">
                    <label class="form-label" for="schedule-pluginId">Chat service</label>
                    <select @class(['form-select', 'is-invalid' => $placeFault !== null]) id="schedule-pluginId" name="pluginId" data-testid="schedulePluginId">
                        @foreach ($transports as $transport)
                            <option value="{{ $transport->id }}" @selected($pluginId === $transport->id)>{{ $transport->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="schedule-place">Channel</label>
                    <input type="text" @class(['form-control', 'is-invalid' => $placeFault !== null]) id="schedule-place" name="place" data-testid="scheduleChannel" value="{{ $was('place', '') }}" maxlength="200" autocomplete="off" aria-describedby="schedule-place-hint">
                    <div class="form-hint" id="schedule-place-hint">Only the report's name and its day are posted. The number of rows is posted only for a report that holds no personal data.</div>
                    @if ($placeFault !== null)
                        <div class="invalid-feedback">{{ $placeFault }}</div>
                    @endif
                </div>
            @endif
        </div>
    </x-modal-page>
</x-layouts.admin>
