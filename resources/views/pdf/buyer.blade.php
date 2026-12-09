@extends('pdf.layout')

@section('content')
    <table class="party">
        <tr><td colspan="4" class="name">{{ $buyer->name }}</td></tr>
        <tr>
            <td class="label">City</td><td style="width: 37%">{{ $buyer->city ?: '—' }}</td>
            <td class="label">Contact person</td><td>{{ $buyer->contact_person ?: '—' }}</td>
        </tr>
        <tr>
            <td class="label">Phone</td><td>{{ $buyer->phone ?: '—' }}</td>
            <td class="label">Address</td><td>{{ $buyer->address ?: '—' }}</td>
        </tr>
        @if ($statusLabel)
            <tr><td class="label">Showing</td><td colspan="3"><b>{{ $statusLabel }}</b> only</td></tr>
        @endif
    </table>

    @include('pdf._summary')

    @if ($part === 'samples')
        <h2>Samples sent <span class="count">({{ number_format($dispatches->count()) }} in {{ count($groups) }} {{ Str::plural('dispatch', count($groups)) }})</span></h2>
        @if ($dispatches->isEmpty())
            <div class="empty">No samples sent to this buyer{{ $statusLabel ? ' in this list' : '' }}.</div>
        @else
            @include('pdf._dispatch_groups', ['hideBuyer' => true, 'showLoaded' => true, 'sampleDetails' => false])
        @endif
    @else
        <h2>Loading by order <span class="count">({{ $orders->count() }} {{ Str::plural('order', $orders->count()) }}, {{ $loadings->count() }} {{ Str::plural('truck', $loadings->count()) }})</span></h2>
        @if ($orders->isEmpty())
            <div class="empty">No trucks loaded for this buyer yet.</div>
        @endif
        @foreach ($orders as ['dispatch' => $order, 'trucks' => $trucks])
            @php $loaded = $order->loadedTotals()[$order->confirmed_quantity_unit] ?? 0; @endphp
            <div class="order-block">
                <table class="order-head">
                    <tr>
                        <td>
                            <div class="order-title">{{ $order->sample->sample_number }} · {{ $order->sample->variety->name }}</div>
                            <div class="sub">Dispatch {{ $order->dispatch_number }} · sent {{ $order->dispatch_date->format('d M Y') }}@if ($order->confirmation_date) · confirmed {{ $order->confirmation_date->format('d M Y') }}@endif</div>
                        </td>
                        <td class="r">
                            <div>Agreed <b>{{ $order->confirmedQuantityLabel() }}</b> · {{ $order->rateLabel() }}</div>
                            <div class="sub">Loaded <b>{{ \App\Models\SampleDispatch::formatQuantity($loaded, $order->confirmed_quantity_unit) }}</b> in {{ $trucks->count() }} {{ Str::plural('truck', $trucks->count()) }} ({{ $order->loadedPercent() ?? 0 }}%) · <span class="st st-{{ $order->stageKey() }}">{{ $order->stageLabel() }}</span></div>
                        </td>
                    </tr>
                </table>
                <table class="grid truck-table">
                    <thead><tr>
                        <th class="no">#</th><th>Truck</th><th>Loaded on</th><th>Driver</th><th class="r">Quantity</th><th class="r">Bags</th><th>Photos</th>
                    </tr></thead>
                    <tbody>
                    @foreach ($trucks as $truck)
                        @php $photos = $truck->photos->take(4)->map(fn ($p) => \App\Support\PdfReport::photo($p->path, 220))->filter()->values(); @endphp
                        <tr>
                            <td class="no">{{ $loop->iteration }}</td>
                            <td class="nowrap"><div class="strong">{{ $truck->truck_number }}</div><div class="sub">{{ $truck->loading_number }}</div></td>
                            <td class="nowrap">{{ $truck->loading_date->format('d M Y') }}</td>
                            <td>{{ $truck->driver_name ?: '—' }}@if ($truck->driver_phone)<div class="sub">{{ $truck->driver_phone }}</div>@endif</td>
                            <td class="r nowrap strong">{{ $truck->quantityLabel() }}</td>
                            <td class="r nowrap">{{ $truck->bag_count ? number_format($truck->bag_count) : '—' }}@if ($truck->packing_type)<div class="sub">{{ $truck->packing_type }}</div>@endif</td>
                            <td class="thumbs">
                                @forelse ($photos as $src)<img src="{{ $src }}" alt="">@empty<span class="muted">No photos</span>@endforelse
                                @if ($truck->photos->count() > 4)<span class="sub">+{{ $truck->photos->count() - 4 }}</span>@endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endforeach
    @endif
@endsection
