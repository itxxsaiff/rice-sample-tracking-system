{{--
    Dispatches as sent: one card per dispatch (one buyer, sent together) with
    its samples listed inside. Each sample has its own answer and can be opened.
    $groups: iterable of collections of SampleDispatch lines (same group_uuid).
--}}
<div class="dispatch-cards">
    @foreach ($groups as $lines)
        @php $first = $lines->first(); @endphp
        <section class="dispatch-card">
            <div class="dispatch-card-head">
                <div class="min-w-0">
                    <a href="{{ route('dispatches.show', $first) }}" class="cell-title mono">{{ $first->groupLabel() }}</a>
                    <span class="small text-muted">· {{ $lines->count() }} {{ Str::plural('sample', $lines->count()) }}</span>
                    <div class="fw-semibold text-truncate">{{ $first->buyer->name }} <span class="cell-sub d-inline">{{ $first->buyer->city }}</span></div>
                </div>
                <div class="text-end small text-nowrap"><span class="text-muted">Sent</span><div class="fw-medium">{{ $first->dispatch_date->format('d M Y') }}</div></div>
            </div>
            @foreach ($lines as $dispatch)
                <div class="dispatch-line" data-href="{{ route('dispatches.show', $dispatch) }}">
                    <div class="dispatch-line-sample min-w-0">
                        <div class="fw-medium text-truncate"><span class="mono">{{ $dispatch->sample->sample_number }}</span> · {{ $dispatch->sample->variety->name }}</div>
                        <div class="cell-sub text-truncate">{{ $dispatch->sample->mill->name }}, {{ $dispatch->sample->mill->city }}@if ($lines->count() > 1) · <span class="mono">{{ $dispatch->dispatch_number }}</span>@endif</div>
                    </div>
                    <div class="dispatch-line-status"><x-status-badge :status="$dispatch->stageKey()">{{ $dispatch->stageLabel() }}</x-status-badge></div>
                    <div class="dispatch-line-agreed small">
                        @if ($dispatch->isConfirmed())
                            <span class="fw-semibold">{{ $dispatch->confirmedQuantityLabel() }}</span>
                            <span class="cell-sub d-block">{{ $dispatch->rateLabel() }}</span>
                        @elseif ($dispatch->isRejected())
                            <span class="text-muted">Rejected {{ $dispatch->rejection_date?->format('d M Y') }}</span>
                        @else
                            <span class="text-muted">—</span>
                        @endif
                    </div>
                    <div class="dispatch-line-action">
                        @if ($dispatch->isPending())
                            <button type="button" class="btn btn-sm btn-soft text-nowrap" data-respond='@json($dispatch->respondData())'><i class="bi bi-reply"></i> Record response</button>
                        @else
                            <i class="bi bi-chevron-right text-muted"></i>
                        @endif
                    </div>
                </div>
            @endforeach
        </section>
    @endforeach
</div>
