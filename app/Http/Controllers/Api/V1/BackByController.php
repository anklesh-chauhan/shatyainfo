<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\BackByRequest;
use App\Services\Field\BackByService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BackByController extends Controller
{
    public function __construct(private BackByService $service) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->service->active($request->user())]);
    }

    public function preview(BackByRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->service->preview($request->user(), $request->validated())]);
    }

    public function store(BackByRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->service->save($request->user(), $request->validated())]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->service->dismiss($request->user(), $id);

        return response()->json(['data' => null]);
    }

    public function finish(Request $request, int $id): JsonResponse
    {
        $this->service->finish($request->user(), $id);

        return response()->json(['data' => $this->service->active($request->user())]);
    }
}
