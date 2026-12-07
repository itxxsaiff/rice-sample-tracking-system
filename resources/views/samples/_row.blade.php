@php
    $row ??= [];
    $millId = $row['mill_id'] ?? null;
    $mill = $millId ? ($mills[$millId] ?? null) : null;
    $base = "samples[{$key}]";
@endphp
<div class="sample-row">
    <div class="sample-row-head">
        <div class="sample-row-num"><span data-row-number>1</span> Sample <span class="sample-row-ref" data-row-ref title="Sample number (given automatically)"></span></div>
        <button type="button" class="btn btn-sm btn-light text-danger" data-remove-row aria-label="Remove this sample"><i class="bi bi-trash"></i> Remove</button>
    </div>
    <div class="row">
        <x-form.picker class="col-md-6 mb-3" :name="$base.'[mill_id]'" label="Rice mill" :source="route('lookup.mills')" required
                       :value="$millId" :display="$mill ? $mill->name.' — '.$mill->city : null"
                       placeholder="Search mill name or city" quick-add="#quickMillModal" quick-label="New mill" />
        <x-form.variety-select class="col-md-6 mb-3" :name="$base.'[rice_variety_id]'" :options="$varieties" :value="$row['rice_variety_id'] ?? null" />
        <x-form.input class="col-md-6 mb-3" :name="$base.'[collection_date]'" type="date" label="Collection date" :value="$row['collection_date'] ?? now()->format('Y-m-d')" required data-row-date />
        <x-form.textarea class="col-md-6 mb-3" :name="$base.'[notes]'" label="Notes" :value="$row['notes'] ?? null" rows="1" placeholder="Moisture, broken %, colour, price indication…" />
        @include('samples._lot', ['prefix' => $base, 'values' => $row])
    </div>
</div>
