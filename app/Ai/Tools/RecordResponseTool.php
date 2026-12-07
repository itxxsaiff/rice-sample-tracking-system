<?php

namespace App\Ai\Tools;

use App\Ai\ActionDraft;
use App\Ai\FormRequestRunner;
use App\Http\Requests\Dispatches\RespondDispatchRequest;
use App\Models\SampleDispatch;
use App\Models\User;
use App\Services\DispatchService;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/** Record a buyer's answer (confirmed / rejected) to a sample, like the "Record response" popup. */
class RecordResponseTool extends WriteTool
{
    use ResolvesDispatchLine;

    public function __construct(private readonly DispatchService $dispatches) {}

    public function name(): string
    {
        return 'propose_record_buyer_response';
    }

    public function description(): string
    {
        return 'Propose recording a buyer\'s answer to one sample sent to them (one dispatch line). Confirmed needs '
            .'confirmed_quantity (maund), rate (Rs per maund), packing_type (bag size) and confirmation_date (default today). '
            .'Rejected needs nothing else. Use find_dispatches to get the line. Shows a confirmation card.';
    }

    public function parameters(): array
    {
        return self::schema([
            'dispatch_id' => self::int('Dispatch line id'),
            'dispatch_number' => self::str('Or the line number, e.g. DSP-0045/2'),
            'status' => self::str('The answer', ['confirmed', 'rejected']),
            'confirmed_quantity' => self::num('Maund'),
            'rate' => self::num('Rs per maund'),
            'packing_type' => self::str('Bag size', array_keys(config('rice.packing_types'))),
            'packing_details' => self::str('Packing notes'),
            'confirmation_date' => self::date('Date confirmed (default today)'),
            'rejection_date' => self::date('Date rejected (default today)'),
        ], ['status']);
    }

    public function prepare(array $args, User $user): ActionDraft
    {
        $dispatch = $this->line($args);
        $status = $args['status'] ?? null;
        if (! in_array($status, ['confirmed', 'rejected'], true)) {
            throw ValidationException::withMessages(['status' => 'status must be confirmed or rejected.']);
        }

        $data = $status === 'confirmed' ? array_filter([
            'status' => 'confirmed',
            'confirmed_quantity' => $args['confirmed_quantity'] ?? null,
            'rate' => $args['rate'] ?? null,
            'packing_type' => self::packing($args['packing_type'] ?? null),
            'packing_details' => filled($args['packing_details'] ?? null) ? trim($args['packing_details']) : null,
            'confirmation_date' => self::dateArg($args, 'confirmation_date') ?? max(now()->toDateString(), $dispatch->dispatch_date->toDateString()),
        ], fn ($v) => $v !== null) : [
            'status' => 'rejected',
            'rejection_date' => self::dateArg($args, 'rejection_date') ?? max(now()->toDateString(), $dispatch->dispatch_date->toDateString()),
        ];

        $validated = FormRequestRunner::run(RespondDispatchRequest::class, $data, $user, ['dispatch' => $dispatch])->validated();
        $dispatch->load(['buyer:id,name,city', 'sample:id,sample_number,mill_id,rice_variety_id', 'sample.mill:id,name,city', 'sample.variety:id,name']);

        $rows = [
            ['Dispatch', $dispatch->dispatch_number.' · sent '.$dispatch->dispatch_date->format('d M Y')],
            ['Buyer', $dispatch->buyer->label()],
            ['Sample', "{$dispatch->sample->sample_number} · {$dispatch->sample->variety->name} · {$dispatch->sample->mill->label()}"],
            ['Answer', $status === 'confirmed' ? 'Confirmed' : 'Rejected'],
        ];
        if ($status === 'confirmed') {
            $rows[] = ['Quantity', SampleDispatch::formatQuantity($validated['confirmed_quantity'], 'maund')];
            $rows[] = ['Rate', 'Rs '.SampleDispatch::number($validated['rate']).' / maund'];
            $rows[] = ['Packing', $validated['packing_type'].' bags'];
            $rows[] = ['Confirmed on', Carbon::parse($validated['confirmation_date'])->format('d M Y')];
            if (filled($validated['packing_details'] ?? null)) {
                $rows[] = ['Packing notes', $validated['packing_details']];
            }
        } else {
            $rows[] = ['Rejected on', Carbon::parse($validated['rejection_date'])->format('d M Y')];
        }
        if (! $dispatch->isPending()) {
            $rows[] = ['Note', 'Changes the answer already saved ('.$dispatch->stageLabel().')'];
        }

        return new ActionDraft(($status === 'confirmed' ? 'Record confirmation' : 'Record rejection').' – '.$dispatch->dispatch_number,
            ['dispatch_id' => $dispatch->id] + $validated, $rows);
    }

    public function execute(array $arguments, User $user): array
    {
        $dispatch = $this->dispatches->respond(SampleDispatch::findOrFail($arguments['dispatch_id']), collect($arguments)->except('dispatch_id')->all(), $user);

        return [
            'message' => $dispatch->isConfirmed()
                ? "{$dispatch->dispatch_number}: confirmed by {$dispatch->buyer->name}, {$dispatch->confirmedQuantityLabel()} at {$dispatch->rateLabel()}. The order is now in the Loading Schedule."
                : "{$dispatch->dispatch_number}: marked as rejected by {$dispatch->buyer->name}.",
            'subject_type' => 'dispatch', 'subject_id' => $dispatch->id,
            'reference' => $dispatch->dispatch_number,
            'url' => self::path('dispatches.show', $dispatch),
        ];
    }
}
