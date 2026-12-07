<?php

namespace App\Http\Controllers;

use App\Models\Buyer;
use App\Models\Mill;
use App\Models\Sample;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * JSON search endpoints for the searchable pickers used in mobile forms.
 */
class LookupController extends Controller
{
    private const LIMIT = 20;

    public function mills(Request $request): JsonResponse
    {
        $mills = Mill::query()->search($request->input('q'))
            ->orderBy('name')->limit(self::LIMIT)->get(['id', 'name', 'city']);

        return response()->json([
            'data' => $mills->map(fn (Mill $m) => ['id' => $m->id, 'label' => $m->name, 'sub' => $m->city]),
        ]);
    }

    public function buyers(Request $request): JsonResponse
    {
        $buyers = Buyer::query()->search($request->input('q'))
            ->orderBy('name')->limit(self::LIMIT)->get(['id', 'name', 'city']);

        return response()->json([
            'data' => $buyers->map(fn (Buyer $b) => ['id' => $b->id, 'label' => $b->name, 'sub' => $b->city]),
        ]);
    }

    public function samples(Request $request): JsonResponse
    {
        $samples = Sample::query()
            ->with(['mill:id,name,city', 'variety:id,name'])
            ->filter(['q' => $request->input('q')])
            ->active() // inactive samples cannot be dispatched
            ->latest('collection_date')->latest('id')
            ->limit(self::LIMIT)->get();

        return response()->json([
            'data' => $samples->map(fn (Sample $s) => SampleDispatchController::sampleOption($s)),
        ]);
    }
}
