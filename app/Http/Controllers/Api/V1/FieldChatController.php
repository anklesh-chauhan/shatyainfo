<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\FieldChatRequest;
use App\Services\Field\FieldChatService;
use Illuminate\Http\JsonResponse;

class FieldChatController extends Controller
{
    public function __invoke(FieldChatRequest $request, FieldChatService $chat): JsonResponse
    {
        return response()->json(['data' => $chat->reply(
            $request->user(),
            $request->validated('message'),
            $request->boolean('report_mode'),
        )]);
    }
}
