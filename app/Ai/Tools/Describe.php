<?php

namespace App\Ai\Tools;

use App\Models\Loading;
use App\Models\Sample;
use App\Models\SampleDispatch;
use App\Support\Quantity;
use App\Support\ReferenceNumber;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/** Compact descriptions of records for the AI model (only the fields it needs). */
final class Describe
{
    /** Needs sample.mill and sample.variety (and buyer) loaded. */
    public static function dispatch(SampleDispatch $d, bool $withSample = true): array
    {
        return array_filter([
            'id' => $d->id,
            'dispatch_number' => $d->dispatch_number,
            'dispatch' => $d->groupLabel() !== $d->dispatch_number ? $d->groupLabel() : null,
            'dispatch_date' => $d->dispatch_date?->toDateString(),
            'buyer' => $d->relationLoaded('buyer') ? $d->buyer?->name : null,
            'buyer_id' => $d->buyer_id,
            'sample' => $withSample && $d->relationLoaded('sample') ? $d->sample?->sample_number : null,
            'variety' => $withSample && $d->relationLoaded('sample') ? $d->sample?->variety?->name : null,
            'mill' => $withSample && $d->relationLoaded('sample') && $d->sample?->relationLoaded('mill') ? $d->sample->mill?->label() : null,
            'status' => $d->stageLabel(),
            'confirmed_quantity' => $d->confirmedQuantityLabel(),
            'rate' => $d->rateLabel(),
            'packing' => $d->packing_type,
            'confirmation_date' => $d->confirmation_date?->toDateString(),
            'rejection_date' => $d->rejection_date?->toDateString(),
            'loaded' => $d->isConfirmed() && $d->relationLoaded('loadings')
                ? (collect($d->loadedTotals())->map(fn ($q, $u) => SampleDispatch::formatQuantity($q, $u))->join(' + ') ?: 'nothing yet')
                : null,
            'remaining' => $d->isConfirmed() && $d->relationLoaded('loadings') && ($left = $d->remainingQuantity())
                ? SampleDispatch::formatQuantity($left, $d->confirmed_quantity_unit) : null,
            'url' => route('dispatches.show', $d, false),
        ], fn ($v) => $v !== null && $v !== '');
    }

    /** Needs mill and variety loaded. */
    public static function sample(Sample $s): array
    {
        return array_filter([
            'id' => $s->id,
            'sample_number' => $s->sample_number,
            'collection_date' => $s->collection_date?->toDateString(),
            'mill' => $s->mill?->label(),
            'mill_id' => $s->mill_id,
            'variety' => $s->variety?->name,
            'notes' => $s->notes ? mb_substr($s->notes, 0, 200) : null,
            'offered_quantity' => $s->lotLabel(),
            'active' => $s->is_active ? null : false,
            'inactive_reason' => $s->is_active ? null : ($s->deactivated_reason === 'sold_out' ? 'fully loaded' : 'switched off by a user'),
            'url' => route('samples.show', $s, false),
        ], fn ($v) => $v !== null && $v !== '');
    }

    public static function loading(Loading $l): array
    {
        return array_filter([
            'id' => $l->id,
            'loading_number' => $l->loading_number,
            'truck_number' => $l->truck_number,
            'loading_date' => $l->loading_date?->toDateString(),
            'quantity' => $l->quantityLabel(),
            'bags' => $l->bag_count,
            'packing' => $l->packing_type,
            'driver' => $l->driver_name,
            'driver_phone' => $l->driver_phone,
            'status' => $l->status->label(),
            'url' => route('loadings.show', $l, false),
        ], fn ($v) => $v !== null && $v !== '');
    }

    /** "SMP-0301" from "SMP-0301", "301" or "smp 301". */
    public static function number(string $type, mixed $value): ?string
    {
        if (! is_scalar($value) || trim((string) $value) === '') {
            return null;
        }
        $value = strtoupper(trim((string) $value));

        // A dispatch line keeps its "/2" part.
        if (preg_match('/^(?:[A-Z]+[\s-]*)?(\d+)(\/\d+)?$/', $value, $m)) {
            return ReferenceNumber::format($type, (int) $m[1]).($m[2] ?? '');
        }

        return $value;
    }

    /** SQL: the quantity converted to maund (1 maund = 40 kg). */
    public static function maundSql(string $quantity, string $unit): string
    {
        return Quantity::maundSql($quantity, $unit);
    }

    /** SQL: "2026-12" from a date column (MySQL / SQLite / PostgreSQL). */
    public static function monthSql(QueryBuilder $query, string $column): string
    {
        return match ($query->getConnection()->getDriverName()) {
            'sqlite' => "strftime('%Y-%m', {$column})",
            'pgsql' => "to_char({$column}, 'YYYY-MM')",
            default => "DATE_FORMAT({$column}, '%Y-%m')",
        };
    }

    public static function round(mixed $value, int $decimals = 2): float|int
    {
        $rounded = round((float) $value, $decimals);

        return floor($rounded) == $rounded ? (int) $rounded : $rounded;
    }

    public static function table(string $name): QueryBuilder
    {
        return DB::table($name);
    }
}
