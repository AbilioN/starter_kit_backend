<?php

namespace App\Http\Controllers\Api\Admin\Reminders;

use App\Application\Reminders\ReminderSettings;
use App\Application\Services\AdminFactory;
use App\Application\UseCases\Admin\Authorization\AuthorizeActionUseCase;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Settings > Reminders (root docs/33 §4, §7): which reminders go to
 * customers and staff, and how long before. Read with `setting-read`,
 * written with `setting-update`. The hours and the 7-day limit are the
 * product's and ride along read-only, for the screen to explain.
 */
class ReminderSettingsController extends Controller
{
    public function __construct(
        private AuthorizeActionUseCase $authorize,
        private ReminderSettings $settings,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), 'setting-read');

        return $this->answer();
    }

    public function update(Request $request): JsonResponse
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), 'setting-update');

        $this->settings->save($request->validate(ReminderSettings::rules()));

        return $this->answer();
    }

    private function answer(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => [
            ...$this->settings->all(),
            'window' => ['from' => (int) config('reminders.window_from', 9), 'to' => (int) config('reminders.window_to', 20)],
            'stale_after_days' => (int) config('reminders.stale_after_days', 7),
            'limits' => ReminderSettings::MAX,
        ]]);
    }
}
