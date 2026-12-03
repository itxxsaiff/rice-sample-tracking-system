<?php

namespace App\Ai\Tools;

use App\Models\SampleDispatch;
use Illuminate\Validation\ValidationException;

/** Finds the one sample-to-buyer line an answer or truck belongs to. */
trait ResolvesDispatchLine
{
    protected function line(array $args): SampleDispatch
    {
        if ($id = self::idArg($args, 'dispatch_id')) {
            return SampleDispatch::find($id) ?? throw ValidationException::withMessages(['dispatch_id' => 'No dispatch line with this id.']);
        }

        $number = Describe::number('dispatch', $args['dispatch_number'] ?? null)
            ?? throw ValidationException::withMessages(['dispatch_number' => 'Give the dispatch line number (e.g. DSP-0045/2) or its id.']);

        $lines = SampleDispatch::query()
            ->where(fn ($q) => $q->where('dispatch_number', $number)->orWhere('group_number', $number))
            ->with('sample:id,sample_number')->orderBy('id')->get();

        $exact = $lines->firstWhere('dispatch_number', $number);
        if ($exact) {
            return $exact;
        }
        if ($lines->count() > 1) {
            throw ValidationException::withMessages(['dispatch_number' => "{$number} has several samples; ask which one: "
                .$lines->map(fn ($l) => "{$l->dispatch_number} ({$l->sample->sample_number})")->join(', ').'.']);
        }

        return $lines->first() ?? throw ValidationException::withMessages(['dispatch_number' => "No dispatch {$number}."]);
    }

    /** "50 kg" from "50kg", "50 KG" or "50". */
    protected static function packing(mixed $value): ?string
    {
        if (blank($value)) {
            return null;
        }

        return preg_match('/^\s*(\d+)\s*(kg|kilo)?s?\s*(bags?)?\s*$/i', (string) $value, $m) ? "{$m[1]} kg" : trim((string) $value);
    }
}
