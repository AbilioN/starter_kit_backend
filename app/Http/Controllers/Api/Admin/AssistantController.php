<?php

namespace App\Http\Controllers\Api\Admin;

use App\Application\UseCases\Assistant\GetAssistantsUseCase;
use App\Application\UseCases\Setting\GetSettingByKeyUseCase;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

class AssistantController extends Controller
{
    // No permission gating, deliberately - same access level the chat
    // widget itself already has (any authenticated admin can start a
    // private chat with any user/admin/assistant today, nothing
    // permission-gated there either). Whether AI is actually enabled for
    // this tenant is enforced separately, where it already was
    // (SendMessageToChatUseCase checks the `features.ai_agent` setting
    // before dispatching to OpenAI) - listing assistants here is harmless
    // either way.
    public function index(GetAssistantsUseCase $getAssistants, GetSettingByKeyUseCase $setting): JsonResponse
    {
        $assistants = array_map(
            fn ($assistant) => $assistant->toDto(),
            $getAssistants->execute(),
        );

        return response()->json([
            'success' => true,
            'data' => $assistants,
            // Whether anything will answer. The settings endpoint needs
            // setting-read, so an admin without it had no way to know, and
            // the panel's AI helper button needs to (a message sent while
            // this is off is silently never answered).
            'ai_agent_enabled' => (bool) ($setting->execute('features.ai_agent')['value'] ?? false),
        ]);
    }
}
