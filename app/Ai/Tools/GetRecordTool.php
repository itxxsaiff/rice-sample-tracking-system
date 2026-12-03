<?php

namespace App\Ai\Tools;

use App\Ai\ToolContext;
use App\Models\Loading;
use App\Models\Sample;
use App\Models\SampleDispatch;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Full details of one sample, dispatch (with all its samples) or truck loading. */
class GetRecordTool extends Tool
{
    public function name(): string
    {
        return 'get_record_details';
    }

    public function description(): string
    {
        return 'Full details of one sample (and every buyer it was sent to), one dispatch (all its samples, answers and trucks) '
            .'or one truck loading. Give its number (SMP-0301, DSP-0045, DSP-0045/2, LD-0012) or id.';
    }

    public function parameters(): array
    {
        return self::schema([
            'type' => self::str('Kind of record', ['sample', 'dispatch', 'loading']),
            'number' => self::str('Reference number'),
            'id' => self::int('Record id (if no number)'),
        ], ['type']);
    }

    public function run(array $args, ToolContext $context): array
    {
        $gate = Gate::forUser($context->user);
        $id = self::idArg($args, 'id');

        switch ($args['type'] ?? null) {
            case 'sample':
                $number = Describe::number('sample', $args['number'] ?? null);
                $sample = Sample::query()
                    ->when($number, fn ($q) => $q->where('sample_number', $number), fn ($q) => $q->whereKey($id))
                    ->with(['mill', 'variety', 'creator:id,name', 'dispatches' => fn ($q) => $q->oldest('dispatch_date')->oldest('id'), 'dispatches.buyer:id,name', 'dispatches.loadings:id,sample_dispatch_id,quantity,quantity_unit,status'])
                    ->firstOrFail();
                $gate->authorize('view', $sample);

                return ['sample' => Describe::sample($sample) + [
                    'mill_phone' => $sample->mill->phone,
                    'recorded_by' => $sample->creator?->name,
                    'sent_to' => $sample->dispatches->map(fn ($d) => Describe::dispatch($d, false))->all(),
                ]];

            case 'dispatch':
                $number = Describe::number('dispatch', $args['number'] ?? null);
                $first = SampleDispatch::query()
                    ->when($number, fn ($q) => str_contains($number, '/')
                        ? $q->where('dispatch_number', $number)
                        : $q->where(fn ($w) => $w->where('group_number', $number)->orWhere('dispatch_number', $number)),
                        fn ($q) => $q->whereKey($id))
                    ->orderBy('id')->firstOrFail();
                $gate->authorize('view', $first);

                // The whole dispatch unless one line (DSP-0045/2) was asked for.
                $lines = $number && str_contains($number, '/')
                    ? collect([$first])
                    : $first->groupLines()->get();
                $lines->load(['buyer:id,name,city,phone', 'sample:id,sample_number,mill_id,rice_variety_id', 'sample.mill:id,name,city', 'sample.variety:id,name', 'loadings']);

                return ['dispatch' => [
                    'dispatch_number' => $first->groupLabel(),
                    'buyer' => $lines->first()->buyer->label(),
                    'buyer_phone' => $lines->first()->buyer->phone,
                    'dispatch_date' => $first->dispatch_date->toDateString(),
                    'notes' => $first->notes,
                    'samples' => $lines->map(fn (SampleDispatch $d) => Describe::dispatch($d) + [
                        'trucks' => $d->loadings->map(fn (Loading $l) => Describe::loading($l))->all(),
                    ])->all(),
                ]];

            case 'loading':
                $number = Describe::number('loading', $args['number'] ?? null);
                $loading = Loading::query()
                    ->when($number, fn ($q) => $q->where('loading_number', $number), fn ($q) => $q->whereKey($id))
                    ->with(['dispatch.buyer:id,name', 'dispatch.sample:id,sample_number,mill_id,rice_variety_id', 'dispatch.sample.mill:id,name,city', 'dispatch.sample.variety:id,name', 'dispatch.loadings'])
                    ->withCount('photos')->firstOrFail();
                $gate->authorize('view', $loading);

                return ['loading' => Describe::loading($loading) + [
                    'receiver' => $loading->receiver_name,
                    'notes' => $loading->notes,
                    'photos' => $loading->photos_count,
                    'order' => Describe::dispatch($loading->dispatch),
                ]];
        }

        throw ValidationException::withMessages(['type' => 'type must be sample, dispatch or loading.']);
    }
}
