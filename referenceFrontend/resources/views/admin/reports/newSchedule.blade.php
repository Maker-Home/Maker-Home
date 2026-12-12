{{--
    A new schedule's page (App\Http\Controllers\Admin\Reports\ShowCreateReportSchedule, REP-5, D317), which
    the list's New schedule leads to: a page that is its form, under the record head (<x-record-head>, the
    part #scheduleHead) with Back alone to the list ($steps), Create where Save stands, and no More and no
    Discard. It is one section, so the head draws no links. The form (#scheduleForm) is sent as a page
    (data-mh-page), its refusal drawn at the top of it and a field's beside the field with what was typed
    kept, and Create can be pressed from the start. Where the person may not make a schedule ($mayCreate
    false) the fields and Create are drawn disabled with the kit's sentence. The report, from those the
    person may run ($reports); one of their saved views ($views), or none; Daily, Weekly or Monthly; and
    a role ($roles) or a chat channel at a message transport in use ($transports) to send it to, the fields
    of the one not chosen hidden (<x-fits>). Where the person may not read the roles or
    the transports, that field is drawn disabled with the kit's sentence; a list the API refused is said
    so in place of its field. Making a schedule asks the person to confirm it is them.
    $idempotencyKey is the key the form sends, so a second press makes no second schedule.
--}}
@use('App\Http\Controllers\Admin\Reports\CreateReportSchedule')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Api\ShownRefusal')
@use('App\Support\Kit\NoPermission')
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
    $whyOff = $mayCreate ? null : NoPermission::WORDS;
@endphp
<x-layouts.admin title="New schedule">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head title="New schedule" :steps="$steps" :form="CreateReportSchedule::PAGE_FORM" save="Create" :save-why-off="$whyOff" part="scheduleHead" :changed="$refused" />
    <div id="scheduleBody" class="mh-record">
        <p class="text-secondary mh-record__line" data-testid="scheduleLine">Each send is the report for the day before. You are asked to confirm it is you.</p>
        <form id="{{ CreateReportSchedule::PAGE_FORM }}" class="mh-record__form" method="post" action="{{ route('admin.reports.schedules.store') }}" data-mh-page data-testid="scheduleForm">
            @csrf
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
            @if ($faults->refusalFor($form) !== null)
                <div class="mh-record__refusal" data-testid="scheduleRefused"><x-refusal :refusal="$faults->refusalFor($form)" /></div>
            @endif
            @if ($whyOff !== null)
                <div class="form-hint mb-3" data-testid="scheduleNoPermission">{{ $whyOff }}</div>
            @endif
            <fieldset @disabled($whyOff !== null) class="mh-record__fields">
                <x-record-section id="scheduleDetails" title="Schedule" card testid="scheduleDetails">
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
                    @php($sendTo = $was('sendTo', CreateReportSchedule::TO_ROLE))
                    <x-choices name="sendTo" id="schedule-sendTo" label="Send to" :value="$sendTo" :choices="[CreateReportSchedule::TO_ROLE => 'A role', CreateReportSchedule::TO_DESTINATION => 'A chat channel']" class="mb-3" />
                    <x-fits :when="'sendTo:'.CreateReportSchedule::TO_ROLE" :current="$sendTo" data-testid="scheduleRole">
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
                    </x-fits>
                    <x-fits :when="'sendTo:'.CreateReportSchedule::TO_DESTINATION" :current="$sendTo" data-testid="schedulePlace">
                        @if ($transports === null)
                            <x-field :form="$form" :faults="$faults" field="pluginId" label="Chat service" type="select" :options="[]" no-permission testid="schedulePluginId" />
                            <x-field :form="$form" :faults="$faults" field="destination" label="Channel" width="medium" disabled testid="scheduleChannel" />
                        @elseif ($transports instanceof ShownRefusal)
                            <x-refusal :refusal="$transports" />
                        @elseif ($transports === [])
                            <p class="text-secondary">No chat service that posts to a channel is in use.</p>
                        @else
                            @php($placeFault = $fault('destination.destination') ?? $fault('destination.pluginId') ?? $fault('destination'))
                            <x-field :form="$form" :faults="$faults" field="pluginId" label="Chat service" type="select" testid="schedulePluginId" :class="$placeFault !== null ? 'is-invalid' : ''"
                                     :options="collect($transports)->mapWithKeys(static fn ($transport): array => [$transport->id => $transport->name])->all()" />
                            <x-field :form="$form" :faults="$faults" field="destination" label="Channel" width="medium" testid="scheduleChannel" value="" maxlength="200" autocomplete="off" :error="$placeFault"
                                     hint="Only the report's name and its day are posted. The number of rows is posted only for a report that holds no personal data." />
                        @endif
                    </x-fits>
                </x-record-section>
            </fieldset>
        </form>
    </div>
</x-layouts.admin>
