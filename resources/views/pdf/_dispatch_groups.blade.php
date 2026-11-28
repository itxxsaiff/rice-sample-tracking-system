{{--
    Dispatch register by dispatch: one dispatch (one buyer, sent together)
    spans its sample rows. $groups: list of collections of SampleDispatch lines.
--}}
@php
    $hideBuyer ??= false;
    $showLoaded ??= false;
    $sampleDetails ??= true;
    $all = collect($groups)->flatten(1);
    $agreed = $all->filter->isConfirmed()->groupBy('confirmed_quantity_unit')->map(fn ($rows) => $rows->sum('confirmed_quantity'));
    $span = 6 - ($hideBuyer ? 1 : 0);
@endphp
<table class="grid grouped">
    <thead>
        <tr>
            <th class="no">#</th>
            <th>Dispatch</th>
            @unless ($hideBuyer)<th>Buyer</th>@endunless
            <th>Sample</th>
            <th>Status</th>
            <th class="r">Agreed</th>
            @if ($showLoaded)<th class="r">Loaded</th>@endif
        </tr>
    </thead>
    @foreach ($groups as $lines)
        @php $first = $lines->first(); $rows = $lines->count(); @endphp
        <tbody class="group {{ $loop->even ? 'even' : '' }}">
            @foreach ($lines as $dispatch)
                <tr>
                    @if ($loop->first)
                        <td class="no" rowspan="{{ $rows }}">{{ $loop->parent->iteration }}</td>
                        <td class="nowrap" rowspan="{{ $rows }}">
                            <div class="strong">{{ $first->groupLabel() }}</div>
                            <div class="sub">{{ $first->dispatch_date->format('d M Y') }}</div>
                            <div class="sub">{{ $rows }} {{ Str::plural('sample', $rows) }}</div>
                        </td>
                        @unless ($hideBuyer)
                            <td rowspan="{{ $rows }}"><div class="strong">{{ $first->buyer->name }}</div><div class="sub">{{ $first->buyer->city }}</div></td>
                        @endunless
                    @endif
                    <td>
                        <div class="strong">{{ $dispatch->sample->sample_number }} · {{ $dispatch->sample->variety->name }}</div>
                        @if ($sampleDetails)<div class="sub">{{ $dispatch->sample->mill->name }}, {{ $dispatch->sample->mill->city }}</div>@endif
                    </td>
                    <td>
                        <span class="st st-{{ $dispatch->stageKey() }}">{{ $dispatch->stageLabel() }}</span>
                        @if ($dispatch->isConfirmed() && $dispatch->confirmation_date)
                            <div class="sub">{{ $dispatch->stageKey() === 'confirmed' ? '' : 'Confirmed ' }}{{ $dispatch->confirmation_date->format('d M Y') }}</div>
                        @endif
                    </td>
                    <td class="r nowrap">
                        @if ($dispatch->isConfirmed())
                            <div class="strong">{{ $dispatch->confirmedQuantityLabel() }}</div>
                            <div class="sub">{{ $dispatch->rateLabel() }}</div>
                            @if ($dispatch->packing_type)<div class="sub">{{ str_ends_with($dispatch->packing_type, 'kg') ? $dispatch->packing_type.' bags' : $dispatch->packing_type }}</div>@endif
                        @elseif ($dispatch->isRejected())
                            <span class="muted">Rejected {{ $dispatch->rejection_date?->format('d M Y') }}</span>
                        @else
                            <span class="muted">—</span>
                        @endif
                    </td>
                    @if ($showLoaded)
                        <td class="r nowrap">
                            @if ($dispatch->isConfirmed())
                                @php $loaded = $dispatch->loadedTotals()[$dispatch->confirmed_quantity_unit] ?? 0; @endphp
                                <div class="strong">{{ \App\Models\SampleDispatch::formatQuantity($loaded, $dispatch->confirmed_quantity_unit) }}</div>
                                <div class="sub">{{ $dispatch->loadings->count() }} {{ Str::plural('truck', $dispatch->loadings->count()) }} · {{ $dispatch->loadedPercent() ?? 0 }}%</div>
                            @else
                                <span class="muted">—</span>
                            @endif
                        </td>
                    @endif
                </tr>
            @endforeach
        </tbody>
    @endforeach
    @if ($agreed->isNotEmpty())
        <tfoot>
            <tr>
                <td colspan="{{ $span - 1 }}">Total agreed</td>
                <td class="r nowrap">{{ $agreed->map(fn ($qty, $unit) => \App\Models\SampleDispatch::formatQuantity($qty, $unit))->implode(', ') }}</td>
                @if ($showLoaded)
                    <td class="r nowrap">{{ $all->filter->isConfirmed()->flatMap->loadings->groupBy('quantity_unit')->map(fn ($rows, $unit) => \App\Models\SampleDispatch::formatQuantity($rows->sum('quantity'), $unit))->implode(', ') ?: '—' }}</td>
                @endif
            </tr>
        </tfoot>
    @endif
</table>
