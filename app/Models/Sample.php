<?php

namespace App\Models;

use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\Syncable;
use App\Support\Quantity;
use App\Support\ReferenceNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Sample extends Model
{
    use HasFactory, RecordsActivity, Syncable;

    protected $fillable = [
        'sample_number', 'mill_id', 'rice_variety_id',
        'collection_date', 'quantity', 'quantity_unit', 'notes',
        'lot_quantity', 'lot_unit', 'lot_bag_kg',
    ];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return [
            'collection_date' => 'date',
            'quantity' => 'decimal:2',
            'lot_quantity' => 'decimal:2',
            'lot_bag_kg' => 'decimal:2',
            'is_active' => 'boolean',
            'deactivated_at' => 'datetime',
        ];
    }

    public function mill(): BelongsTo
    {
        return $this->belongsTo(Mill::class);
    }

    public function variety(): BelongsTo
    {
        return $this->belongsTo(RiceVariety::class, 'rice_variety_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** City is derived from the mill rather than duplicated on the sample. */
    public function city(): ?string
    {
        return $this->mill?->city;
    }

    public function quantityLabel(): ?string
    {
        if ($this->quantity === null) {
            return null;
        }

        return rtrim(rtrim(number_format((float) $this->quantity, 2), '0'), '.').' '.$this->quantity_unit;
    }

    /** The quantity the mill is offering, in maund (null when not given). */
    public function lotMaund(): ?float
    {
        return $this->lot_quantity !== null ? Quantity::toMaund($this->lot_quantity, $this->lot_unit, $this->lot_bag_kg) : null;
    }

    /** "2,000 bags × 40 kg" or "500 maund". */
    public function lotLabel(): ?string
    {
        if ($this->lot_quantity === null) {
            return null;
        }
        $qty = SampleDispatch::number($this->lot_quantity);

        return $this->lot_unit === 'bag'
            ? "{$qty} bags × ".SampleDispatch::number($this->lot_bag_kg).' kg'
            : SampleDispatch::formatQuantity($this->lot_quantity, $this->lot_unit);
    }

    /** A maund figure shown in the sample's own unit, e.g. 1000 maund of 40 kg bags → "1,000 bags". */
    public function inLotUnit(float $maund): string
    {
        $kg = $maund * Quantity::KG_PER_MAUND;

        return match ($this->lot_unit) {
            'bag' => SampleDispatch::number(round($kg / (float) $this->lot_bag_kg, 2)).' bags',
            'kg' => SampleDispatch::number(round($kg, 2)).' kg',
            'ton' => SampleDispatch::number(round($kg / 1000, 3)).' ton',
            default => SampleDispatch::number(round($maund, 2)).' maund',
        };
    }

    public function inactiveLabel(): ?string
    {
        if ($this->is_active) {
            return null;
        }

        return $this->deactivated_reason === 'sold_out' ? 'Inactive · fully loaded' : 'Inactive';
    }

    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    public function dispatches(): HasMany
    {
        return $this->hasMany(SampleDispatch::class);
    }

    /** Dispatched samples are part of buyer history and cannot be deleted. */
    public function hasHistory(): bool
    {
        return $this->dispatches()->exists();
    }

    public function scopeFilter(Builder $query, array $filters): void
    {
        $term = trim((string) ($filters['q'] ?? ''));

        $query
            ->when($term !== '', function (Builder $q) use ($term) {
                $like = '%'.$term.'%';
                $q->where(fn (Builder $w) => $w
                    ->where('sample_number', 'like', $like)
                    ->orWhere('notes', 'like', $like)
                    ->orWhereHas('mill', fn (Builder $m) => $m->where('name', 'like', $like)->orWhere('city', 'like', $like))
                    ->orWhereHas('variety', fn (Builder $v) => $v->where('name', 'like', $like)));
            })
            ->when($filters['mill_id'] ?? null, fn (Builder $q, $id) => $q->where('mill_id', $id))
            ->when($filters['variety_id'] ?? null, fn (Builder $q, $id) => $q->where('rice_variety_id', $id))
            ->when($filters['city'] ?? null, fn (Builder $q, $city) => $q->whereHas('mill', fn (Builder $m) => $m->where('city', $city)))
            ->when($filters['from'] ?? null, fn (Builder $q, $date) => $q->whereDate('collection_date', '>=', $date))
            ->when($filters['to'] ?? null, fn (Builder $q, $date) => $q->whereDate('collection_date', '<=', $date))
            ->tap(fn (Builder $q) => ReferenceNumber::whereBetween($q, 'sample_number', ReferenceNumber::parse($filters['from_no'] ?? null), ReferenceNumber::parse($filters['to_no'] ?? null)))
            ->when(($filters['active'] ?? null) === 'yes', fn (Builder $q) => $q->where('is_active', true))
            ->when(($filters['active'] ?? null) === 'no', fn (Builder $q) => $q->where('is_active', false))
            ->when(($filters['sent'] ?? null) === 'no', fn (Builder $q) => $q->doesntHave('dispatches'))
            ->when(($filters['sent'] ?? null) === 'yes', fn (Builder $q) => $q->has('dispatches'));
    }
}
