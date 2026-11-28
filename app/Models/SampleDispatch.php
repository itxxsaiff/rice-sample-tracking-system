<?php

namespace App\Models;

use App\Enums\DispatchStatus;
use App\Enums\LoadingStatus;
use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\Syncable;
use App\Support\ReferenceNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class SampleDispatch extends Model
{
    use HasFactory, RecordsActivity, Syncable;

    protected $fillable = ['sample_id', 'buyer_id', 'dispatch_date', 'notes'];

    protected $attributes = ['status' => 'pending'];

    /** A dispatch saved without a group is a one-sample dispatch under its own number. */
    protected static function booted(): void
    {
        static::creating(function (SampleDispatch $dispatch) {
            $dispatch->uuid ??= (string) Str::uuid();
            $dispatch->group_uuid ??= $dispatch->uuid;
            $dispatch->group_number ??= $dispatch->dispatch_number;
        });
    }

    protected function casts(): array
    {
        return [
            'dispatch_date' => 'date',
            'confirmation_date' => 'date',
            'rejection_date' => 'date',
            'responded_at' => 'datetime',
            'loading_completed_at' => 'datetime',
            'confirmed_quantity' => 'decimal:2',
            'rate' => 'decimal:2',
            'status' => DispatchStatus::class,
            'loading_status' => LoadingStatus::class,
        ];
    }

    public function sample(): BelongsTo
    {
        return $this->belongsTo(Sample::class);
    }

    public function buyer(): BelongsTo
    {
        return $this->belongsTo(Buyer::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function responder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responded_by');
    }

    public function isPending(): bool
    {
        return $this->status === DispatchStatus::Pending;
    }

    public function isConfirmed(): bool
    {
        return $this->status === DispatchStatus::Confirmed;
    }

    public function isRejected(): bool
    {
        return $this->status === DispatchStatus::Rejected;
    }

    public function hasHistory(): bool
    {
        return ! $this->isPending();
    }

    /** Every sample in the same dispatch (same buyer, sent together), this one included. */
    public function groupLines(): HasMany
    {
        return $this->hasMany(SampleDispatch::class, 'group_uuid', 'group_uuid')->orderBy('id');
    }

    /** The dispatch number (DSP-0037) — the same for every sample sent together. */
    public function groupLabel(): string
    {
        return $this->group_number ?: $this->dispatch_number;
    }

    public function loadings(): HasMany
    {
        return $this->hasMany(Loading::class)->orderBy('loading_date')->orderBy('id');
    }

    /** Whether any truck loading has been recorded against this order. */
    public function hasLoadings(): bool
    {
        return $this->relationLoaded('loadings') ? $this->loadings->isNotEmpty() : $this->loadings()->exists();
    }

    /** What the "Record response" popup needs (needs buyer, sample.mill and sample.variety loaded). */
    public function respondData(): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'version' => (int) $this->version,
            'action' => route('dispatches.respond.update', $this),
            'number' => $this->dispatch_number,
            'buyer' => $this->buyer->name,
            'sample' => $this->sample->sample_number.' · '.$this->sample->variety->name,
            'mill' => $this->sample->mill->name.', '.$this->sample->mill->city,
            'sent' => $this->dispatch_date->format('Y-m-d'),
            'sent_label' => $this->dispatch_date->format('d M Y'),
            'status' => $this->isPending() ? null : $this->status->value,
            // Trucks already loaded: the order can only be corrected, not rejected.
            'locked' => $this->isConfirmed() && $this->hasLoadings(),
            'values' => [
                'confirmed_quantity' => $this->confirmed_quantity !== null ? (float) $this->confirmed_quantity : null,
                'confirmed_quantity_unit' => $this->confirmed_quantity_unit,
                'rate' => $this->rate !== null ? (float) $this->rate : null,
                'rate_unit' => $this->rate_unit,
                'packing_type' => $this->packing_type,
                'packing_details' => $this->packing_details,
                'confirmation_date' => $this->confirmation_date?->format('Y-m-d'),
            ],
        ];
    }

    public function isLoadingCompleted(): bool
    {
        return $this->loading_status === LoadingStatus::Completed;
    }

    /** Can more trucks be recorded? Only for confirmed orders that are not closed. */
    public function acceptsLoadings(): bool
    {
        return $this->isConfirmed() && ! $this->isLoadingCompleted();
    }

    /**
     * Total loaded per unit, e.g. ['maund' => 450.0].
     *
     * @return array<string, float>
     */
    public function loadedTotals(): array
    {
        return $this->loadings->groupBy('quantity_unit')
            ->map(fn ($rows) => (float) $rows->sum('quantity'))->all();
    }

    /** Loaded share of the confirmed quantity (same unit only), 0–100, or null if not comparable. */
    public function loadedPercent(): ?int
    {
        $confirmed = (float) $this->confirmed_quantity;
        $loaded = $this->loadedTotals()[$this->confirmed_quantity_unit] ?? null;

        if ($confirmed <= 0 || $loaded === null) {
            return $this->hasLoadings() ? null : 0;
        }

        return (int) min(100, round($loaded / $confirmed * 100));
    }

    public function remainingQuantity(): ?float
    {
        if (! $this->confirmed_quantity) {
            return null;
        }

        $remaining = (float) $this->confirmed_quantity - ($this->loadedTotals()[$this->confirmed_quantity_unit] ?? 0);

        return $remaining > 0 ? round($remaining, 2) : null;
    }

    public function confirmedQuantityLabel(): ?string
    {
        return self::formatQuantity($this->confirmed_quantity, $this->confirmed_quantity_unit);
    }

    public function rateLabel(): ?string
    {
        if ($this->rate === null) {
            return null;
        }

        return 'Rs '.self::number($this->rate).' '.(config('rice.rate_units')[$this->rate_unit] ?? $this->rate_unit);
    }

    /** Human label for the "where is this order" column. */
    public function stageLabel(): string
    {
        return $this->isConfirmed() && $this->loading_status
            ? $this->loading_status->label()
            : $this->status->label();
    }

    public function stageKey(): string
    {
        return $this->isConfirmed() && $this->loading_status
            ? ($this->loading_status === LoadingStatus::Completed ? 'completed' : ($this->loading_status === LoadingStatus::InProgress ? 'in_progress' : 'confirmed'))
            : $this->status->value;
    }

    public static function number(mixed $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2), '0'), '.');
    }

    public static function formatQuantity(mixed $quantity, ?string $unit): ?string
    {
        if ($quantity === null) {
            return null;
        }

        $units = ['maund' => 'maund', 'kg' => 'kg', 'ton' => 'ton', 'bag' => 'bags'];

        return self::number($quantity).' '.($units[$unit] ?? $unit);
    }

    public function scopeFilter(Builder $query, array $filters): void
    {
        $term = trim((string) ($filters['q'] ?? ''));

        $query
            ->when($term !== '', function (Builder $q) use ($term) {
                $like = '%'.$term.'%';
                $q->where(fn (Builder $w) => $w
                    ->where('dispatch_number', 'like', $like)
                    ->orWhereHas('buyer', fn (Builder $b) => $b->where('name', 'like', $like)->orWhere('city', 'like', $like))
                    ->orWhereHas('sample', fn (Builder $s) => $s->where('sample_number', 'like', $like)
                        ->orWhereHas('mill', fn (Builder $m) => $m->where('name', 'like', $like))));
            })
            ->when($filters['status'] ?? null, fn (Builder $q, $status) => $q->where('status', $status))
            ->when($filters['loading_status'] ?? null, fn (Builder $q, $status) => $q->where('loading_status', $status))
            ->when($filters['buyer_id'] ?? null, fn (Builder $q, $id) => $q->where('buyer_id', $id))
            ->when($filters['sample_id'] ?? null, fn (Builder $q, $id) => $q->where('sample_id', $id))
            ->when($filters['mill_id'] ?? null, fn (Builder $q, $id) => $q->whereHas('sample', fn (Builder $s) => $s->where('mill_id', $id)))
            ->when($filters['variety_id'] ?? null, fn (Builder $q, $id) => $q->whereHas('sample', fn (Builder $s) => $s->where('rice_variety_id', $id)))
            ->tap(fn (Builder $q) => ReferenceNumber::whereBetween($q, 'group_number', ReferenceNumber::parse($filters['from_no'] ?? null), ReferenceNumber::parse($filters['to_no'] ?? null)))
            ->when($filters['from'] ?? null, fn (Builder $q, $date) => $q->whereDate('dispatch_date', '>=', $date))
            ->when($filters['to'] ?? null, fn (Builder $q, $date) => $q->whereDate('dispatch_date', '<=', $date));
    }
}
