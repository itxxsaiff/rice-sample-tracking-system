<?php

namespace App\Ai\Tools;

use App\Ai\ToolContext;
use App\Models\Buyer;
use App\Models\Mill;
use App\Models\RiceVariety;
use App\Models\Sample;
use App\Models\SampleDispatch;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * A download link to one of the app's existing PDF registers. The PDF is made
 * by the normal PDF routes, which check sign-in and permissions themselves.
 */
class PdfReportTool extends Tool
{
    private const REPORTS = ['sample_register', 'dispatch_register', 'records', 'buyer', 'mill'];

    private const RECORD_TYPES = ['dispatches', 'confirmations', 'rejections', 'loadings', 'completed'];

    public function name(): string
    {
        return 'create_pdf_report';
    }

    public function description(): string
    {
        return 'Make a PDF report the user can download. sample_register (samples; by sample number range, mill, variety, city, sent); '
            .'dispatch_register (dispatches; by dispatch number range, status, buyer, mill, variety); '
            .'records (history by date range: record_type dispatches | confirmations | rejections | loadings (trucks) | completed); '
            .'buyer (buyer_id; part samples = samples sent, or loadings = trucks with photos); mill (mill_id; part samples or responses). '
            .'A download button appears under your reply.';
    }

    public function parameters(): array
    {
        return self::schema([
            'report' => self::str('Which report', self::REPORTS),
            'record_type' => self::str('For report=records', self::RECORD_TYPES),
            'part' => self::str('For buyer: samples | loadings. For mill: samples | responses', ['samples', 'loadings', 'responses']),
            'buyer_id' => self::int('Buyer (buyer report, or filter)'),
            'mill_id' => self::int('Mill (mill report, or filter)'),
            'variety_id' => self::int('Filter by variety'),
            'city' => self::str('Sample register: mill city'),
            'status' => self::str('Dispatch register: answer', ['pending', 'confirmed', 'rejected']),
            'sent' => self::str('Sample register: sent yes/no', ['yes', 'no']),
            'from_number' => self::str('Sample/dispatch register: number range start'),
            'to_number' => self::str('Sample/dispatch register: number range end'),
            'date_from' => self::date('Records: from date'),
            'date_to' => self::date('Records: to date'),
        ], ['report']);
    }

    public function run(array $args, ToolContext $context): array
    {
        $gate = Gate::forUser($context->user);
        $id = fn (string $key, string $model) => $this->existing($args, $key, $model);
        $number = fn (string $key) => filled($args[$key] ?? null) ? (string) $args[$key] : null;

        switch ($args['report'] ?? null) {
            case 'sample_register':
                $gate->authorize('viewAny', Sample::class);
                $query = array_filter([
                    'mill_id' => $id('mill_id', Mill::class), 'variety_id' => $id('variety_id', RiceVariety::class),
                    'city' => $args['city'] ?? null, 'sent' => in_array($args['sent'] ?? null, ['yes', 'no'], true) ? $args['sent'] : null,
                    'from_no' => $number('from_number'), 'to_no' => $number('to_number'),
                ]);
                [$label, $url] = ['Sample Register', route('samples.pdf', $query, false)];
                break;

            case 'dispatch_register':
                $gate->authorize('viewAny', SampleDispatch::class);
                $query = array_filter([
                    'status' => in_array($args['status'] ?? null, ['pending', 'confirmed', 'rejected'], true) ? $args['status'] : null,
                    'buyer_id' => $id('buyer_id', Buyer::class), 'mill_id' => $id('mill_id', Mill::class), 'variety_id' => $id('variety_id', RiceVariety::class),
                    'from_no' => $number('from_number'), 'to_no' => $number('to_number'),
                ]);
                [$label, $url] = ['Dispatch Register', route('dispatches.pdf', $query, false)];
                break;

            case 'records':
                $gate->authorize('viewAny', SampleDispatch::class);
                $type = in_array($args['record_type'] ?? null, self::RECORD_TYPES, true) ? $args['record_type'] : 'dispatches';
                $query = array_filter([
                    'type' => $type,
                    'buyer_id' => $id('buyer_id', Buyer::class), 'mill_id' => $id('mill_id', Mill::class), 'variety_id' => $id('variety_id', RiceVariety::class),
                    'from' => self::dateArg($args, 'date_from'), 'to' => self::dateArg($args, 'date_to'),
                ]);
                $names = ['dispatches' => 'Dispatch', 'confirmations' => 'Confirmation', 'rejections' => 'Rejection', 'loadings' => 'Truck Loading', 'completed' => 'Completed Order'];
                [$label, $url] = [$names[$type].' Register', route('records.pdf', $query, false)];
                break;

            case 'buyer':
                $buyer = Buyer::find(self::idArg($args, 'buyer_id')) ?? throw ValidationException::withMessages(['buyer_id' => 'Give the buyer_id (from search_directory).']);
                $gate->authorize('view', $buyer);
                $part = ($args['part'] ?? null) === 'loadings' ? 'loadings' : 'samples';
                [$label, $url] = [($part === 'loadings' ? 'Buyer Loading Register' : 'Buyer Dispatch Register').' – '.$buyer->name, route('buyers.pdf', [$buyer, 'part' => $part], false)];
                break;

            case 'mill':
                $mill = Mill::find(self::idArg($args, 'mill_id')) ?? throw ValidationException::withMessages(['mill_id' => 'Give the mill_id (from search_directory).']);
                $gate->authorize('view', $mill);
                $part = ($args['part'] ?? null) === 'responses' ? 'responses' : 'samples';
                [$label, $url] = [($part === 'responses' ? 'Mill Response Register' : 'Mill Sample Register').' – '.$mill->name, route('mills.pdf', [$mill, 'part' => $part], false)];
                break;

            default:
                throw ValidationException::withMessages(['report' => 'report must be one of: '.implode(', ', self::REPORTS).'.']);
        }

        $context->attach($label, $url);

        return ['pdf' => $label, 'status' => 'A download button for this PDF is shown under your reply. Do not write the link yourself.'];
    }

    /** An optional id filter that must point to an existing record. */
    private function existing(array $args, string $key, string $model): ?int
    {
        if (blank($args[$key] ?? null)) {
            return null;
        }

        $id = self::idArg($args, $key);
        if (! $id || ! $model::whereKey($id)->exists()) {
            throw ValidationException::withMessages([$key => "No record found with {$key} ".json_encode($args[$key]).'.']);
        }

        return $id;
    }
}
