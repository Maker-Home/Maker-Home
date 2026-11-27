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
    <x-modal-page title="New schedule" id="newSchedule" testid="scheduleForm" save="Create the schedule"
                  :back="route('admin.reports.schedules.index')" :action="route('admin.reports.schedules.store')"
                  :refusal="$faults->refusalFor($form)">
        <x-slot:line>Each send is the report for the day before. You are asked to confirm it is you.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @if ($reports instanceof ShownRefusal)
            <div class="mb-3">
                <div class="form-label required">Report</div>
                <x-refusal :refusal="$reports" />
            </div>
        @else
            <x-field :form="$form" :faults="$faults" field="reportKey" label="Report" type="select" :options="['' => 'Choose a report'] + $reportNames" value="" required />
        @endif
        @if ($views instanceof ShownRefusal)
            <div class="mb-3">
                <div class="form-label">Saved view</div>
                <x-refusal :refusal="$views" />
            </div>
        @else
            <x-field :form="$form" :faults="$faults" field="savedViewId" label="Saved view" type="select" value=""
                     :options="['' => 'None'] + collect($views)->mapWithKeys(static fn ($view): array => [$view->id => ($reportNames[$view->reportKey] ?? $view->reportKey).': '.$view->name])->all()"
                     hint="One of your views of the report chosen. Its filters and group are copied now, so changing the view later changes nothing sent." />
        @endif
        <x-choices name="frequency" id="schedule-frequency" label="Frequency" :value="$was('frequency', 'monthly')" :choices="['daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly']" class="mb-3" :form="$form" field="frequency" :faults="$faults" />
        <x-choices name="sendTo" id="schedule-sendTo" label="Send to" :value="$was('sendTo', CreateReportSchedule::TO_ROLE)" :choices="[CreateReportSchedule::TO_ROLE => 'A role', CreateReportSchedule::TO_PLACE => 'A chat channel']" class="mb-3" />
        <div data-mh-shown-when="sendTo:{{ CreateReportSchedule::TO_ROLE }}" data-testid="scheduleRole">
            @if ($roles instanceof ShownRefusal)
                <div class="mb-3">
                    <div class="form-label">Role</div>
                    <x-refusal :refusal="$roles" />
                </div>
            @else
                <x-field :form="$form" :faults="$faults" field="roleId" label="Role" type="select" value="" testid="scheduleRoleId" :no-permission="$roles === null"
                         :options="['' => 'Choose a role'] + collect($roles ?? [])->mapWithKeys(static fn ($role): array => [$role->id => $role->name])->all()"
                         hint="Each person who holds the role when it is sent is sent the report." />
            @endif
        </div>
        <div data-mh-shown-when="sendTo:{{ CreateReportSchedule::TO_PLACE }}" data-testid="schedulePlace">
            @if ($transports === null)
                <x-field :form="$form" :faults="$faults" field="pluginId" label="Chat service" type="select" :options="[]" no-permission testid="schedulePluginId" />
                <x-field :form="$form" :faults="$faults" field="place" label="Channel" disabled testid="scheduleChannel" />
            @elseif ($transports instanceof ShownRefusal)
                <x-refusal :refusal="$transports" />
            @elseif ($transports === [])
                <p class="text-secondary">No chat service that posts to a channel is in use.</p>
            @else
                @php($placeFault = $fault('place.place') ?? $fault('place.pluginId') ?? $fault('place'))
                <x-field :form="$form" :faults="$faults" field="pluginId" label="Chat service" type="select" testid="schedulePluginId" :class="$placeFault !== null ? 'is-invalid' : ''"
                         :options="collect($transports)->mapWithKeys(static fn ($transport): array => [$transport->id => $transport->name])->all()" />
                <x-field :form="$form" :faults="$faults" field="place" label="Channel" testid="scheduleChannel" value="" maxlength="200" autocomplete="off" :error="$placeFault"
                         hint="Only the report's name and its day are posted. The number of rows is posted only for a report that holds no personal data." />
            @endif
        </div>
    </x-modal-page>
</x-layouts.admin>
