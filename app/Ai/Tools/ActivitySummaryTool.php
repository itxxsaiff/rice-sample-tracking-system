<?php

namespace App\Ai\Tools;

use App\Ai\ToolContext;
use App\Models\Activity;
use App\Models\SampleDispatch;
use Illuminate\Support\Facades\Gate;

/** What happened in the factory on a day or over a period, plus what is waiting. */
class ActivitySummaryTool extends Tool
{
    public function __construct(private readonly StatisticsTool $statistics) {}

    public function name(): string
    {
        return 'get_activity_summary';
    }

    public function description(): string
    {
        return 'Factory activity summary for a day or period (default today): samples received and from which mills, samples sent '
            .'and to which buyers, confirmations, rejections, trucks loaded, orders completed, what is still waiting, and the latest activity log.';
    }

    public function parameters(): array
    {
        return self::schema([
            'date_from' => self::date('Period start (default today)'),
            'date_to' => self::date('Period end (default same as start)'),
        ]);
    }

    public function run(array $args, ToolContext $context): array
    {
        Gate::forUser($context->user)->authorize('viewAny', SampleDispatch::class);

        $from = self::dateArg($args, 'date_from') ?? now()->toDateString();
        $to = self::dateArg($args, 'date_to') ?? $from;
        $period = ['date_from' => $from, 'date_to' => $to];
        $stat = fn (string $metric, string $group = 'none', int $limit = 10) => $this->statistics->run(
            ['metric' => $metric, 'group_by' => $group, 'limit' => $limit] + $period, $context,
        );

        $received = $stat('samples_received', 'mill');
        $sent = $stat('samples_sent', 'buyer');

        $activities = Activity::query()
            ->with('user:id,name')
            ->whereIn('subject_type', ['mill', 'buyer', 'sample', 'dispatch', 'loading'])
            ->whereNot(fn ($q) => $q->where('subject_type', 'sample')->where('event', 'dispatched'))
            ->whereNot(fn ($q) => $q->where('subject_type', 'dispatch')->where('event', 'loading_recorded'))
            ->whereDate('created_at', '>=', $from)->whereDate('created_at', '<=', $to)
            ->latest('id')->limit(15)->get();

        return [
            'period' => compact('from', 'to'),
            'samples_received' => $received['totals'] + ['by_mill' => $received['groups'] ?? []],
            'samples_sent' => $sent['totals'] + ['by_buyer' => $sent['groups'] ?? []],
            'confirmations' => $stat('confirmations')['totals'],
            'rejections' => $stat('rejections')['totals'],
            'trucks_loaded' => $stat('trucks_loaded')['totals'],
            'orders_completed' => $stat('orders_completed')['totals'],
            'waiting_now' => [
                'samples_awaiting_buyer_response' => SampleDispatch::where('status', 'pending')->count(),
                'confirmed_orders_to_load' => SampleDispatch::where('status', 'confirmed')->whereIn('loading_status', ['pending', 'in_progress'])->count(),
            ],
            'activity_log' => $activities->map(fn (Activity $a) => $a->created_at->format('Y-m-d H:i').' · '.$a->user->name.': '.$a->description)->all(),
        ];
    }
}
