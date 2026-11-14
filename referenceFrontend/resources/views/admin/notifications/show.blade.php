{{--
    One notification (App\Http\Controllers\Admin\Notifications\ShowNotification): what it is, its wording
    for each channel with a preview of each, its shared places, and a test sent to the person alone.
--}}
@php
    use App\ApiClient\Channel;
    use App\Support\Admin\IntegrationWords;
    $saved = [];
    foreach ($notification->wording as $channelWording) {
        $saved[$channelWording->channel instanceof Channel ? $channelWording->channel->value : $channelWording->channel] = $channelWording;
    }
    $channels = array_values(array_filter($notification->channels, static fn (Channel|string $channel): bool => $channel instanceof Channel));
    $places = $notification->sharedPlaces;
@endphp
<x-layouts.admin :title="$notification->key">
    <div class="page-header d-print-none">
        <div class="page-pretitle"><a href="{{ route('admin.notifications') }}">Notifications</a></div>
        <h1 class="page-title">{{ $notification->key }}</h1>
    </div>

    <x-admin.feedback :refusal="$refusal" :notice="$notice" />

    <div class="row row-cards">
        <div class="col-12 col-lg-5">
            <section class="card" aria-labelledby="definitionTitle">
                <div class="card-header"><h2 class="card-title" id="definitionTitle">What it is</h2></div>
                <div class="card-body">
                    <dl class="row mb-0" data-testid="definition">
                        <dt class="col-sm-5">Triggered by</dt>
                        <dd class="col-sm-7">{{ $notification->hook === null ? 'Not a hook' : (is_string($notification->hook) ? $notification->hook : $notification->hook->value) }}</dd>
                        <dt class="col-sm-5">Who is told</dt>
                        <dd class="col-sm-7">{{ IntegrationWords::audience($notification->audience) }}</dd>
                        <dt class="col-sm-5">Channels</dt>
                        <dd class="col-sm-7">{{ implode(', ', array_map(IntegrationWords::channel(...), $notification->channels)) }}</dd>
                        <dt class="col-sm-5">When it goes</dt>
                        <dd class="col-sm-7">{{ IntegrationWords::timing($notification->timing) }}</dd>
                        <dt class="col-sm-5">Can be turned off</dt>
                        <dd class="col-sm-7">{{ $notification->canBeTurnedOff ? 'Yes' : 'No' }}</dd>
                    </dl>
                </div>
            </section>

            @if ($mayManage && $channels !== [])
                <section class="card mt-3" aria-labelledby="testTitle">
                    <div class="card-header"><h2 class="card-title" id="testTitle">Send yourself a test</h2></div>
                    <div class="card-body">
                        <p class="text-secondary">It goes to you alone, with the saved wording, and is marked as a test.</p>
                        <div class="btn-list">
                            @foreach ($channels as $channel)
                                <form method="post" action="{{ route('admin.notifications.test', ['notificationKey' => $notification->key]) }}" data-testid="testForm">
                                    @csrf
                                    <input type="hidden" name="channel" value="{{ $channel->value }}">
                                    <input type="hidden" name="idempotencyKey" value="{{ $testKey }}{{ $loop->index }}">
                                    <button type="submit" class="btn btn-outline-secondary">Send a test by {{ mb_strtolower(IntegrationWords::channel($channel)) }}</button>
                                </form>
                            @endforeach
                        </div>
                    </div>
                </section>
            @endif
        </div>

        <div class="col-12 col-lg-7">
            <section class="card" aria-labelledby="wordingTitle">
                <div class="card-header"><h2 class="card-title" id="wordingTitle">Wording</h2></div>
                <div class="card-body">
                    @if ($mayManage)
                        <form method="post" action="{{ route('admin.notifications.change', ['notificationKey' => $notification->key]) }}" data-testid="wordingForm" novalidate>
                            @csrf
                            @foreach ($channels as $channel)
                                @php
                                    $wording = $saved[$channel->value] ?? null;
                                    $hasSubject = $channel === Channel::Email || $wording?->subject !== null;
                                    $subjectField = 'wording.'.$channel->value.'.subject';
                                    $bodyField = 'wording.'.$channel->value.'.body';
                                    $subjectAtFault = $refusal !== null && $refusal->concerns($subjectField);
                                    $bodyAtFault = $refusal !== null && $refusal->concerns($bodyField);
                                @endphp
                                <fieldset class="mb-4">
                                    <legend class="h4">{{ IntegrationWords::channel($channel) }}</legend>
                                    @if ($hasSubject)
                                        <input type="hidden" name="drawn[wording][{{ $channel->value }}][subject]" value="{{ $wording?->subject ?? '' }}">
                                    @endif
                                    <input type="hidden" name="drawn[wording][{{ $channel->value }}][body]" value="{{ $wording?->body ?? '' }}">
                                    @if ($hasSubject)
                                        <div class="mb-2">
                                            <label class="form-label" for="subject{{ $loop->index }}">Subject</label>
                                            <input type="text" @class(['form-control', 'is-invalid' => $subjectAtFault]) id="subject{{ $loop->index }}" name="wording[{{ $channel->value }}][subject]" value="{{ old($subjectField, $wording?->subject ?? '') }}" @if ($subjectAtFault) aria-invalid="true" aria-describedby="subject{{ $loop->index }}Error" @endif>
                                            @if ($subjectAtFault)
                                                <div class="invalid-feedback" id="subject{{ $loop->index }}Error">{{ $refusal->fields[$subjectField] }}</div>
                                            @endif
                                        </div>
                                    @endif
                                    <div class="mb-2">
                                        <label class="form-label" for="body{{ $loop->index }}">Body</label>
                                        <textarea @class(['form-control', 'is-invalid' => $bodyAtFault]) id="body{{ $loop->index }}" name="wording[{{ $channel->value }}][body]" rows="6" @if ($bodyAtFault) aria-invalid="true" aria-describedby="body{{ $loop->index }}Error" @endif>{{ old($bodyField, $wording?->body ?? '') }}</textarea>
                                        @if ($bodyAtFault)
                                            <div class="invalid-feedback" id="body{{ $loop->index }}Error">{{ $refusal->fields[$bodyField] }}</div>
                                        @endif
                                    </div>
                                    <button type="submit" class="btn btn-outline-primary" formaction="{{ route('admin.notifications.preview', ['notificationKey' => $notification->key]) }}" name="previewChannel" value="{{ $channel->value }}">Preview the {{ mb_strtolower(IntegrationWords::channel($channel)) }}</button>
                                </fieldset>
                            @endforeach

                            @if ($showPlaces)
                                <fieldset class="mb-4" data-testid="sharedPlaces">
                                    <legend class="h4">Shared places it is posted to</legend>
                                    <p class="form-hint">Nothing personal can be addressed to a shared place. Leave a row empty to remove it.</p>
                                    <input type="hidden" name="drawn[placeCount]" value="{{ count($places) }}">
                                    @foreach ($places as $drawnRow => $drawnPlace)
                                        <input type="hidden" name="drawn[places][{{ $drawnRow }}][providerId]" value="{{ $drawnPlace->providerId }}">
                                        <input type="hidden" name="drawn[places][{{ $drawnRow }}][place]" value="{{ $drawnPlace->place }}">
                                    @endforeach
                                    @php
                                        // One row for each place saved and each row the form sent back, and one empty row.
                                        $sentRows = old('places');
                                        $rowCount = count($places) + 1;
                                        if (is_array($sentRows) && $sentRows !== []) {
                                            $rowCount = max($rowCount, max(array_map('intval', array_keys($sentRows))) + 1);
                                        }
                                    @endphp
                                    @foreach (range(0, $rowCount - 1) as $row)
                                        @php
                                            $place = $places[$row] ?? null;
                                            $providerField = 'places.'.$row.'.providerId';
                                            $placeField = 'places.'.$row.'.place';
                                            $providerAtFault = $refusal !== null && $refusal->concerns($providerField);
                                            $placeAtFault = $refusal !== null && $refusal->concerns($placeField);
                                            $chosen = old($providerField, $place?->providerId ?? '');
                                        @endphp
                                        <div class="row g-2 mb-2" data-testid="sharedPlace">
                                            <div class="col-12 col-md-6">
                                                <label class="form-label" for="placeProvider{{ $row }}">Message provider</label>
                                                @if ($transports !== null)
                                                    <select @class(['form-select', 'is-invalid' => $providerAtFault]) id="placeProvider{{ $row }}" name="places[{{ $row }}][providerId]" @if ($providerAtFault) aria-invalid="true" aria-describedby="placeProvider{{ $row }}Error" @endif>
                                                        <option value="">None</option>
                                                        @foreach ($transports as $transport)
                                                            <option value="{{ $transport->id }}" @selected($chosen === $transport->id)>{{ $transport->name }}</option>
                                                        @endforeach
                                                        @if ($chosen !== '' && ! in_array($chosen, array_map(static fn (\App\ApiClient\Provider $transport): string => $transport->id, $transports), true))
                                                            <option value="{{ $chosen }}" selected>{{ $chosen }}</option>
                                                        @endif
                                                    </select>
                                                @else
                                                    <input type="text" @class(['form-control', 'is-invalid' => $providerAtFault]) id="placeProvider{{ $row }}" name="places[{{ $row }}][providerId]" value="{{ $chosen }}" autocomplete="off" aria-describedby="placeProvider{{ $row }}Hint{{ $providerAtFault ? ' placeProvider'.$row.'Error' : '' }}" @if ($providerAtFault) aria-invalid="true" @endif>
                                                    <div class="form-hint" id="placeProvider{{ $row }}Hint">The message provider's id, shown on its page.</div>
                                                @endif
                                                @if ($providerAtFault)
                                                    <div class="invalid-feedback" id="placeProvider{{ $row }}Error">{{ $refusal->fields[$providerField] }}</div>
                                                @endif
                                            </div>
                                            <div class="col-12 col-md-6">
                                                <label class="form-label" for="placeName{{ $row }}">Place</label>
                                                <input type="text" @class(['form-control', 'is-invalid' => $placeAtFault]) id="placeName{{ $row }}" name="places[{{ $row }}][place]" value="{{ old($placeField, $place?->place ?? '') }}" autocomplete="off" @if ($placeAtFault) aria-invalid="true" aria-describedby="placeName{{ $row }}Error" @endif>
                                                @if ($placeAtFault)
                                                    <div class="invalid-feedback" id="placeName{{ $row }}Error">{{ $refusal->fields[$placeField] }}</div>
                                                @endif
                                            </div>
                                        </div>
                                    @endforeach
                                </fieldset>
                            @endif

                            <p class="text-secondary">Saving may ask you to prove it is you again.</p>
                            <button type="submit" class="btn btn-primary">Save the wording</button>
                        </form>
                    @else
                        @foreach ($notification->wording as $wording)
                            <h3 class="h4">{{ IntegrationWords::channel($wording->channel) }}</h3>
                            @if ($wording->subject !== null)
                                <p><strong>{{ $wording->subject }}</strong></p>
                            @endif
                            <pre class="mb-3" tabindex="0">{{ $wording->body }}</pre>
                        @endforeach
                    @endif
                </div>
            </section>

            @if ($preview !== null)
                <section class="card mt-3" id="preview" aria-labelledby="previewTitle" data-testid="preview">
                    <div class="card-header"><h2 class="card-title" id="previewTitle">Preview by {{ mb_strtolower($preview['channel'] ?? '') }}</h2></div>
                    <div class="card-body">
                        <p class="text-secondary">As it would be sent. Nothing was sent and nothing was saved.</p>
                        @if (($preview['subject'] ?? null) !== null)
                            <p><strong>{{ $preview['subject'] }}</strong></p>
                        @endif
                        <pre class="mb-0" tabindex="0">{{ $preview['body'] ?? '' }}</pre>
                    </div>
                </section>
            @endif
        </div>
    </div>
</x-layouts.admin>
