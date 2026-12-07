<?php

namespace App\Support;

/** Converting rice quantities to maund (1 maund = 40 kg), the unit orders are in. */
final class Quantity
{
    public const KG_PER_MAUND = 40;

    /** Maund for a quantity; bags need the bag size in kg. Null if it can't be worked out. */
    public static function toMaund(mixed $quantity, ?string $unit, mixed $bagKg = null): ?float
    {
        if (! is_numeric($quantity)) {
            return null;
        }
        $kg = $unit === 'bag' ? (is_numeric($bagKg) ? (float) $bagKg : null) : config("rice.unit_kg.{$unit}");

        return $kg ? (float) $quantity * $kg / self::KG_PER_MAUND : null;
    }

    /** SQL expression: a quantity column converted to maund (unknown units count as 0). */
    public static function maundSql(string $quantity, string $unit): string
    {
        $cases = collect(config('rice.unit_kg'))
            ->map(fn ($kg, $u) => "WHEN '{$u}' THEN {$quantity} * ".((float) $kg / self::KG_PER_MAUND))
            ->join(' ');

        return "CASE {$unit} {$cases} ELSE 0 END";
    }
}
