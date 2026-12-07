<?php

namespace App\Services;

use App\Enums\DispatchStatus;
use App\Models\Loading;
use App\Models\Sample;
use App\Models\SampleDispatch;
use App\Models\User;
use App\Support\Quantity;

/**
 * Stock of a sample: what the mill offers (lot), what buyers confirmed (sold),
 * what has been loaded on trucks. A sample switches itself off once the whole
 * offered quantity is loaded, and back on if that is no longer true (e.g. a
 * truck was removed). It can also be switched off and on by hand.
 */
class SampleStockService
{
    /** @return array{lot: ?float, sold: float, loaded: float, remaining: ?float, unsold: ?float} in maund */
    public function figures(Sample $sample): array
    {
        $lot = $sample->lotMaund();
        $sold = (float) SampleDispatch::query()->where('sample_id', $sample->id)->where('status', DispatchStatus::Confirmed)
            ->toBase()->selectRaw('coalesce(sum('.Quantity::maundSql('confirmed_quantity', 'confirmed_quantity_unit').'),0) as m')->value('m');
        $loaded = $this->loaded($sample);

        return [
            'lot' => $lot,
            'sold' => round($sold, 2),
            'loaded' => round($loaded, 2),
            'remaining' => $lot !== null ? round(max(0, $lot - $loaded), 2) : null,
            'unsold' => $lot !== null ? round(max(0, $lot - $sold), 2) : null,
        ];
    }

    /** Re-check after trucks or the offered quantity changed. */
    public function refresh(Sample|int $sample): Sample
    {
        $sample = $sample instanceof Sample ? $sample : Sample::findOrFail($sample);
        $lot = $sample->lotMaund();
        $soldOut = $lot !== null && $lot > 0 && $this->loaded($sample) >= $lot - 0.001;

        if ($soldOut && $sample->is_active) {
            $this->switch($sample, false, 'sold_out', "Sample {$sample->sample_number} fully loaded ({$sample->lotLabel()}): made inactive automatically");
        } elseif (! $soldOut && ! $sample->is_active && $sample->deactivated_reason === 'sold_out') {
            $this->switch($sample, true, null, "Sample {$sample->sample_number} active again: not fully loaded any more");
        }

        return $sample;
    }

    /** Switched on or off by a user. */
    public function setActive(Sample $sample, bool $active, User $user): Sample
    {
        if ($sample->is_active === $active) {
            return $sample;
        }

        return $this->switch($sample, $active, $active ? null : 'manual', $active
            ? "Sample {$sample->sample_number} made active by {$user->name}"
            : "Sample {$sample->sample_number} made inactive by {$user->name}");
    }

    private function switch(Sample $sample, bool $active, ?string $reason, string $description): Sample
    {
        $sample->is_active = $active;
        $sample->deactivated_at = $active ? null : now();
        $sample->deactivated_reason = $reason;
        $sample->save();
        $sample->recordActivity($active ? 'activated' : 'deactivated', $description);

        return $sample;
    }

    private function loaded(Sample $sample): float
    {
        return (float) Loading::query()
            ->whereIn('sample_dispatch_id', SampleDispatch::query()->where('sample_id', $sample->id)->select('id'))
            ->toBase()->selectRaw('coalesce(sum('.Quantity::maundSql('quantity', 'quantity_unit').'),0) as m')->value('m');
    }
}
