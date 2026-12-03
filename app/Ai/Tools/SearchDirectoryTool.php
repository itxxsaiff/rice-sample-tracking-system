<?php

namespace App\Ai\Tools;

use App\Ai\ToolContext;
use App\Models\Buyer;
use App\Models\Mill;
use App\Models\RiceVariety;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/** Find rice mills (suppliers), buyers or rice varieties by name, city, contact or phone. */
class SearchDirectoryTool extends Tool
{
    public function name(): string
    {
        return 'search_directory';
    }

    public function description(): string
    {
        return 'Find rice mills (the suppliers), buyers or rice varieties by name, city, contact person or phone. '
            .'Use it to get the id of a mill, buyer or variety the user mentions before any other tool. '
            .'Several matches = ask the user which one. Leave query empty to list them.';
    }

    public function parameters(): array
    {
        return self::schema([
            'type' => self::str('What to search', ['mill', 'buyer', 'variety']),
            'query' => self::str('Name or part of it, city, contact or phone (any spelling the user used)'),
            'city' => self::str('Only in this city (mills and buyers)'),
            'limit' => self::limit(),
        ], ['type']);
    }

    public function run(array $args, ToolContext $context): array
    {
        $type = in_array($args['type'] ?? null, ['mill', 'buyer', 'variety'], true) ? $args['type'] : 'mill';
        $query = trim((string) ($args['query'] ?? ''));
        $limit = self::rows($args, 15);

        if ($type === 'variety') {
            Gate::forUser($context->user)->authorize('viewAny', RiceVariety::class);
            $base = RiceVariety::query()->withCount('samples');
            $rows = $this->match($base, $query, fn (Builder $q, string $t) => $q->where('name', 'like', "%{$t}%"))
                ->orderByDesc('is_active')->orderBy('name')->limit($limit)->get();

            return [
                'type' => 'variety',
                'results' => $rows->map(fn (RiceVariety $v) => [
                    'id' => $v->id, 'name' => $v->name, 'active' => (bool) $v->is_active,
                    'samples' => $v->samples_count, 'exact' => $this->exact($v->name, $query),
                ])->all(),
            ];
        }

        $model = $type === 'mill' ? Mill::class : Buyer::class;
        Gate::forUser($context->user)->authorize('viewAny', $model);

        $base = $model::query()
            ->when(filled($args['city'] ?? null), fn ($q) => $q->where('city', 'like', '%'.trim($args['city']).'%'))
            ->withCount($type === 'mill' ? 'samples' : 'dispatches');
        $total = (clone $base)->count();
        $rows = $this->match($base, $query, fn (Builder $q, string $t) => $q->search($t))
            ->orderBy('name')->limit($limit)->get();

        return [
            'type' => $type,
            'total_in_directory' => $total,
            'results' => $rows->map(fn ($r) => array_filter([
                'id' => $r->id, 'name' => $r->name, 'city' => $r->city,
                'contact_person' => $r->contact_person, 'phone' => $r->phone,
                $type === 'mill' ? 'samples' : 'samples_sent' => $type === 'mill' ? $r->samples_count : $r->dispatches_count,
                'exact' => $this->exact($r->name, $query),
                'url' => self::path($type === 'mill' ? 'mills.show' : 'buyers.show', $r),
            ], fn ($v) => $v !== null))->all(),
        ];
    }

    /** Whole phrase first; if nothing matches, any of its words (so "ABC mill" still finds "ABC Rice Mills"). */
    private function match(Builder $base, string $query, callable $apply): Builder
    {
        if ($query === '') {
            return $base;
        }

        $full = $apply(clone $base, $query);
        if ((clone $full)->exists()) {
            return $full;
        }

        $words = collect(preg_split('/\s+/', $query))
            ->map(fn ($w) => trim($w, ' ,.-'))
            ->filter(fn ($w) => mb_strlen($w) >= 3 && ! in_array(mb_strtolower($w), ['rice', 'mill', 'mills', 'traders', 'trading', 'and', 'the', 'company', 'pvt', 'ltd'], true))
            ->values();

        if ($words->isEmpty()) {
            return $full;
        }

        return $base->where(function (Builder $q) use ($words, $apply) {
            foreach ($words as $word) {
                $q->orWhere(fn (Builder $w) => $apply($w, $word));
            }
        });
    }

    private function exact(string $name, string $query): bool
    {
        return $query !== '' && mb_strtolower(trim($name)) === mb_strtolower($query);
    }
}
