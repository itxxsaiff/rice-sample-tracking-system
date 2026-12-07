{{-- Quantity the mill is offering with this sample, e.g. 2000 bags of 40 kg (optional).
     When all of it has been loaded on trucks the sample becomes inactive by itself. --}}
@php
    $prefix ??= '';
    $field = fn (string $f) => $prefix ? "{$prefix}[{$f}]" : $f;
    $bagSizes = collect(config('rice.packing_types'))->keys()->mapWithKeys(fn ($p) => [(string) (float) $p => $p])->all();
    $unit = $values['lot_unit'] ?? 'bag';
@endphp
<div class="col-12 mb-0 lot-fields" data-lot>
    <label class="form-label">Available quantity <span class="text-muted fw-normal small">(optional)</span></label>
    <div class="row g-2">
        <x-form.input class="col-5 col-md-4 mb-0" :name="$field('lot_quantity')" type="number" step="0.01" min="0" inputmode="decimal"
                      :value="isset($values['lot_quantity']) ? (float) $values['lot_quantity'] : null" placeholder="e.g. 2000" aria-label="Available quantity" />
        <x-form.select class="col-3 col-md-3 mb-0" :name="$field('lot_unit')" :options="config('rice.lot_units')" :value="$unit" aria-label="Unit" data-lot-unit />
        <x-form.select :class="'col-4 col-md-3 mb-0'.($unit !== 'bag' ? ' d-none' : '')" :name="$field('lot_bag_kg')" :options="$bagSizes"
                       :value="isset($values['lot_bag_kg']) ? (string) (float) $values['lot_bag_kg'] : '40'" aria-label="Bag size" data-lot-bag />
    </div>
    <div class="form-text">When this whole quantity has been loaded on trucks, the sample becomes inactive automatically.</div>
</div>
