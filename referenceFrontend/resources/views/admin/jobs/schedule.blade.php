{{--
    The form that schedules one job or runs it now (App\Http\Controllers\Admin\Jobs\ShowScheduleForm):
    when it runs, a time typed in the organization's time zone for a job that runs once, and a field for
    each parameter the job declares. The API asks for a fresh proof when the form is sent.
--}}
@php
    $fieldError = static fn (string $field): ?string => $refusal?->fields[$field] ?? null;
@endphp
<x-layouts.admin title="Schedule {{ $jobKey }}">
    <div class="page-header d-print-none">
        <h1 class="page-title">Schedule {{ $jobKey }}</h1>
        <p class="mb-0"><a href="{{ route('admin.jobs.schedulable') }}">Jobs that can be scheduled</a></p>
    </div>
    @if ($job === null)
        <x-refusal :refusal="$findRefusal" />
    @else
        <section class="card" aria-labelledby="scheduleFormTitle" data-testid="scheduleForm">
            <div class="card-header"><h2 class="card-title" id="scheduleFormTitle">When and how it runs</h2></div>
            <div class="card-body">
                <p>{{ $job->description }}</p>
                @if ($refusal !== null)
                    <x-refusal :refusal="$refusal" />
                @endif
                <form method="post" action="{{ route('admin.jobs.scheduleJob', ['job' => $jobKey]) }}" novalidate>
                    @csrf
                    <div class="mb-3">
                        <label class="form-label required" for="schedule">When it runs</label>
                        <select @class(['form-select', 'is-invalid' => $fieldError('schedule') !== null]) id="schedule" name="schedule" aria-describedby="scheduleHelp{{ $fieldError('schedule') !== null ? ' scheduleError' : '' }}">
                            @foreach (['minutely' => 'Every minute', '10minutely' => 'Every ten minutes', 'hourly' => 'Every hour', 'daily' => 'Every day at midnight in '.$zone->getName(), 'midnight' => 'Every day at 00:00 UTC', 'morning' => 'Every day at 08:00 UTC', 'weekly' => 'Every Sunday at 00:00 UTC', 'once' => 'Once, at the time below'] as $scheduleName => $scheduleLabel)
                                <option value="{{ $scheduleName }}" @selected(old('schedule', 'daily') === $scheduleName)>{{ $scheduleLabel }}</option>
                            @endforeach
                        </select>
                        <div class="form-hint" id="scheduleHelp">A job that runs once runs at its time, in the background, and is then removed.</div>
                        @if ($fieldError('schedule') !== null)
                            <div class="invalid-feedback" id="scheduleError">{{ $fieldError('schedule') }}</div>
                        @endif
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="runAt">The time it runs once, in {{ $zone->getName() }}</label>
                        <input type="datetime-local" @class(['form-control', 'is-invalid' => $fieldError('runAt') !== null]) id="runAt" name="runAt" value="{{ old('runAt', '') }}" @if ($fieldError('runAt') !== null) aria-describedby="runAtError" aria-invalid="true" @endif>
                        @if ($fieldError('runAt') !== null)
                            <div class="invalid-feedback" id="runAtError">{{ $fieldError('runAt') }}</div>
                        @endif
                    </div>
                    @foreach ($job->parameters as $parameter)
                        @php
                            $parameterType = is_string($parameter->type) ? $parameter->type : $parameter->type->value;
                            $parameterError = $fieldError('parameters.'.$parameter->name) ?? $fieldError('parameters');
                            $parameterId = 'parameter-'.$loop->index;
                        @endphp
                        <div class="mb-3">
                            <input type="hidden" name="types[{{ $parameter->name }}]" value="{{ $parameterType }}">
                            <label @class(['form-label', 'required' => $parameter->required]) for="{{ $parameterId }}">{{ $parameter->name }}</label>
                            @if ($parameterType === 'boolean')
                                <select @class(['form-select', 'is-invalid' => $parameterError !== null]) id="{{ $parameterId }}" name="parameters[{{ $parameter->name }}]" @if ($parameterError !== null) aria-describedby="{{ $parameterId }}-error" aria-invalid="true" @endif>
                                    <option value="" @selected(old('parameters.'.$parameter->name, '') === '')>Not given</option>
                                    <option value="true" @selected(old('parameters.'.$parameter->name) === 'true')>true</option>
                                    <option value="false" @selected(old('parameters.'.$parameter->name) === 'false')>false</option>
                                </select>
                            @else
                                <input type="{{ $parameterType === 'number' ? 'number' : 'text' }}" @if ($parameterType === 'number') step="any" @endif
                                       @class(['form-control', 'is-invalid' => $parameterError !== null]) id="{{ $parameterId }}" name="parameters[{{ $parameter->name }}]"
                                       value="{{ old('parameters.'.$parameter->name, '') }}" autocomplete="off" @if ($parameterError !== null) aria-describedby="{{ $parameterId }}-error" aria-invalid="true" @endif>
                            @endif
                            @if ($parameterError !== null)
                                <div class="invalid-feedback" id="{{ $parameterId }}-error">{{ $parameterError }}</div>
                            @endif
                        </div>
                    @endforeach
                    <div class="btn-list">
                        <button type="submit" class="btn btn-primary">Put it on the schedule</button>
                        <button type="submit" class="btn btn-outline-primary" name="runNow" value="1">Run it once now</button>
                    </div>
                    <p class="form-hint mt-3 mb-0">Scheduling a job asks you to prove who you are again, on the sign-in page. Its runs are the system's doing at your request.</p>
                </form>
            </div>
        </section>
    @endif
</x-layouts.admin>
