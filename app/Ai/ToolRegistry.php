<?php

namespace App\Ai;

use App\Ai\Tools\Tool;
use App\Ai\Tools\WriteTool;
use App\Exceptions\WorkflowException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

/**
 * The only operations the assistant can use. Each is an explicit Laravel
 * class; there is no SQL or code execution. Failures are returned to the
 * model as short, safe messages so it can ask the user or correct itself.
 */
class ToolRegistry
{
    /** @var list<class-string<Tool>> */
    private const TOOLS = [
        Tools\SearchDirectoryTool::class,
        Tools\FindSamplesTool::class,
        Tools\FindDispatchesTool::class,
        Tools\FindLoadingsTool::class,
        Tools\GetRecordTool::class,
        Tools\HistoryTool::class,
        Tools\StatisticsTool::class,
        Tools\ActivitySummaryTool::class,
        Tools\PdfReportTool::class,
        Tools\AddDirectoryEntryTool::class,
        Tools\UpdateDirectoryEntryTool::class,
        Tools\AddSamplesTool::class,
        Tools\DispatchSamplesTool::class,
        Tools\RecordResponseTool::class,
        Tools\RecordLoadingTool::class,
        Tools\SetSampleActiveTool::class,
    ];

    /** @var array<string, Tool>|null */
    private ?array $tools = null;

    /** @return array<string, Tool> */
    public function all(): array
    {
        return $this->tools ??= collect(self::TOOLS)
            ->map(fn (string $class) => app($class))
            ->keyBy(fn (Tool $tool) => $tool->name())
            ->all();
    }

    public function definitions(): array
    {
        return array_values(array_map(fn (Tool $t) => $t->definition(), $this->all()));
    }

    public function writeTool(string $name): WriteTool
    {
        $tool = $this->all()[$name] ?? null;

        return $tool instanceof WriteTool ? $tool : throw new InvalidArgumentException("Unknown write tool {$name}");
    }

    /** Run a tool call from the model; always returns data for the model, never throws. */
    public function call(string $name, string $arguments, ToolContext $context): array
    {
        $tool = $this->all()[$name] ?? null;
        if (! $tool) {
            return ['error' => "There is no tool named {$name}."];
        }

        $args = json_decode($arguments ?: '{}', true);
        if (! is_array($args)) {
            return ['error' => 'The arguments were not valid JSON.'];
        }

        try {
            return $tool->run($args, $context);
        } catch (ValidationException $e) {
            return ['error' => 'invalid_or_missing', 'problems' => collect($e->errors())->flatten()->unique()->values()->all(),
                'next' => 'Ask the user for what is missing or wrong (in their language). Do not invent values.'];
        } catch (AuthorizationException) {
            return ['error' => 'not_allowed', 'message' => 'The signed-in user is not allowed to do this.'];
        } catch (ModelNotFoundException) {
            return ['error' => 'not_found', 'message' => 'No such record. Check the number or search again.'];
        } catch (WorkflowException $e) {
            return ['error' => 'not_possible', 'message' => $e->getMessage()];
        } catch (Throwable $e) {
            Log::error('AI tool failed', ['tool' => $name, 'error' => $e->getMessage(), 'file' => $e->getFile().':'.$e->getLine()]);

            return ['error' => 'failed', 'message' => 'This lookup failed on the server. Tell the user and suggest the normal page instead.'];
        }
    }
}
