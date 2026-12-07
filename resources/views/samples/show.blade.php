<x-layouts.app :title="$sample->sample_number" :back="route('samples.index')">
    <div class="row g-4">
        <div class="col-lg-8">
            <div class="card mb-4">
                <div class="card-body">
                    <div class="d-flex flex-wrap gap-3 justify-content-between align-items-start">
                        <div class="d-flex gap-3 align-items-center min-w-0">
                            <span class="stat-icon tone-navy"><i class="bi bi-basket"></i></span>
                            <div class="min-w-0">
                                <div class="small-caps">Sample</div>
                                <h1 class="h4 fw-bold mb-0 mono">{{ $sample->sample_number }}
                                    @if ($sample->is_active)
                                        <span class="badge rounded-pill bg-success-subtle text-success-emphasis border border-success-subtle align-middle fw-semibold" style="font-size:.7rem">Active</span>
                                    @else
                                        <span class="badge rounded-pill text-bg-light border text-muted align-middle fw-semibold" style="font-size:.7rem">{{ $sample->inactiveLabel() }}</span>
                                    @endif
                                </h1>
                            </div>
                        </div>
                        <div class="page-actions">
                            @if ($sample->is_active)
                                <a href="{{ route('dispatches.create', ['sample_ids' => [$sample->id]]) }}" class="btn btn-primary"><i class="bi bi-send"></i> Dispatch</a>
                            @endif
                            <a href="{{ route('samples.edit', $sample) }}" class="btn btn-light"><i class="bi bi-pencil"></i> Edit</a>
                            @can('update', $sample)
                                <form method="POST" action="{{ route('samples.active', $sample) }}"
                                      @if ($sample->is_active) data-confirm="Sample {{ $sample->sample_number }} stays in the register but can no longer be dispatched. You can make it active again at any time." data-confirm-title="Make this sample inactive?" data-confirm-button="Make inactive" @endif>
                                    @csrf @method('PATCH')
                                    <input type="hidden" name="active" value="{{ $sample->is_active ? 0 : 1 }}">
                                    @if ($sample->is_active)
                                        <button class="btn btn-light w-100"><i class="bi bi-pause-circle"></i> Make inactive</button>
                                    @else
                                        <button class="btn btn-primary w-100"><i class="bi bi-play-circle"></i> Make active</button>
                                    @endif
                                </form>
                            @endcan
                            @can('delete', $sample)
                                <form method="POST" action="{{ route('samples.destroy', $sample) }}" data-confirm="Sample {{ $sample->sample_number }} has not been dispatched and will be permanently deleted." data-confirm-title="Delete sample?" data-confirm-button="Delete">
                                    @csrf @method('DELETE')
                                    <button class="btn btn-outline-danger w-100" aria-label="Delete"><i class="bi bi-trash"></i></button>
                                </form>
                            @endcan
                        </div>
                    </div>
                    <hr>
                    <dl class="detail-list">
                        <div><dt>Rice mill</dt><dd><a href="{{ route('mills.show', $sample->mill) }}">{{ $sample->mill->name }}</a></dd></div>
                        <div><dt>City</dt><dd>{{ $sample->city() }}</dd></div>
                        <div><dt>Variety</dt><dd>{{ $sample->variety->name }}</dd></div>
                        <div><dt>Collected</dt><dd>{{ $sample->collection_date->format('d M Y') }}</dd></div>
                        <div><dt>Sample size</dt><dd>{{ $sample->quantityLabel() ?? '—' }}</dd></div>
                        <div><dt>Recorded by</dt><dd>{{ $sample->creator?->name ?? '—' }}</dd></div>
                        @if ($sample->notes)<div style="grid-column: 1 / -1"><dt>Notes</dt><dd class="fw-normal">{!! nl2br(e($sample->notes)) !!}</dd></div>@endif
                    </dl>
                </div>
            </div>
            @if ($stock['lot'] !== null)
                <div class="card mb-4">
                    <div class="card-header"><h2>Quantity</h2></div>
                    <div class="card-body">
                        @php $pct = $stock['lot'] > 0 ? min(100, round($stock['loaded'] / $stock['lot'] * 100)) : 0; @endphp
                        <dl class="detail-list mb-3">
                            <div><dt>Offered by the mill</dt><dd>{{ $sample->lotLabel() }}</dd></div>
                            <div><dt>Sold (confirmed)</dt><dd>{{ $sample->inLotUnit($stock['sold']) }}</dd></div>
                            <div><dt>Loaded on trucks</dt><dd>{{ $sample->inLotUnit($stock['loaded']) }}</dd></div>
                            <div><dt>Still to load</dt><dd>{{ $sample->inLotUnit($stock['remaining']) }}</dd></div>
                            <div><dt>Not sold yet</dt><dd>{{ $sample->inLotUnit($stock['unsold']) }}</dd></div>
                        </dl>
                        <div class="progress" role="progressbar" aria-label="Loaded" aria-valuenow="{{ $pct }}" aria-valuemin="0" aria-valuemax="100" style="height:8px"><div class="progress-bar" style="width: {{ $pct }}%"></div></div>
                        <div class="small text-muted mt-1">{{ $pct }}% loaded. The sample becomes inactive by itself when everything is loaded.</div>
                    </div>
                </div>
            @endif
            <div class="card mb-4">
                <div class="card-header justify-content-between">
                    <h2>Dispatched to buyers <span class="badge rounded-pill text-bg-light border ms-1">{{ $sample->dispatches->count() }}</span></h2>
                    @if ($sample->is_active)
                        <a href="{{ route('dispatches.create', ['sample_ids' => [$sample->id]]) }}" class="btn btn-sm btn-soft text-nowrap"><i class="bi bi-send"></i> Send to buyer</a>
                    @endif
                </div>
                @if ($sample->dispatches->isEmpty())
                    <x-empty-state icon="send" title="Not sent to any buyer yet" text="One sample can be sent to several buyers; each response is tracked separately." />
                @else
                    @include('dispatches._table', ['dispatches' => $sample->dispatches->each->setRelation('sample', $sample), 'hideSample' => true])
                @endif
            </div>
            @stack('sample-sections')
        </div>
        <div class="col-lg-4">
            @if ($sample->photo_path)
                <div class="card mb-4 overflow-hidden">
                    <a href="{{ route('samples.photo', $sample) }}" target="_blank" rel="noopener"><img src="{{ route('samples.photo', $sample) }}" alt="Sample {{ $sample->sample_number }}" class="w-100" style="max-height:360px;object-fit:cover"></a>
                </div>
            @endif
            <div class="card">
                <div class="card-header"><h2>History</h2></div>
                <div class="card-body">@include('partials.activity-timeline', ['activities' => $sample->activities])</div>
            </div>
        </div>
    </div>
</x-layouts.app>
