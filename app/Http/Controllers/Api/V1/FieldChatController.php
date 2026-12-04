<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\FieldChatRequest;
use App\Http\Requests\Api\V1\StoreChatVisitRequest;
use App\Services\Field\FieldChatService;
use App\Services\Field\FieldChatVisitService;
use Illuminate\Http\JsonResponse;

class FieldChatController extends Controller
{
    public function __invoke(FieldChatRequest $request, FieldChatService $chat): JsonResponse
    {
        $message = $request->validated('message');
        $user = $request->user();
        $explicitVisit = $request->boolean('visit_mode') || $request->filled('visit_stop');
        $mentionsVisit = $request->has('visit_mode') && ! $request->boolean('report_mode')
            && preg_match('/^(?:(?:i\s+)?(?:visited|met(?:\s+with)?)\s+|log (?:a )?visit\b)/iu', $message)
            && FieldChatVisitService::canLog($user);
        if ($explicitVisit || $mentionsVisit) {
            $reply = app(FieldChatVisitService::class)->reply($user, $message, $request->validated('visit_stop'), $explicitVisit,
                $request->safe()->only(['outcome_answer', 'outcome_id', 'ask_outcome', 'skip_outcome', 'revision', 'visit_context']));
            if ($reply !== null) {
                return response()->json(['data' => $reply]);
            }
        }

        return response()->json(['data' => $chat->reply(
            $user,
            $message,
            $request->boolean('report_mode'),
        )]);
    }

    public function saveVisit(StoreChatVisitRequest $request, FieldChatVisitService $visits): JsonResponse
    {
        return response()->json(['data' => $visits->save($request->user(), $request->validated())]);
    }
}
