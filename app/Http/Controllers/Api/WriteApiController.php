<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\AttendanceEditController;
use App\Http\Controllers\Controller;
use App\Models\Webhook;
use App\Services\ActivityLog;
use App\Services\DayEditor;
use App\Services\EmployeeManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Endpoints that change data. They need a token with write access, and every change
 * is in the Activity Log under "API: <token name>", like a change made on the website.
 */
class WriteApiController extends Controller
{
    /** POST /api/employees — add a person, or rename one (body: user_id, name). */
    public function saveEmployee(Request $request, EmployeeManager $employees)
    {
        $data = $request->validate([
            'user_id' => ['required', 'string', 'max:24', 'regex:/^[0-9A-Za-z_-]+$/'],
            'name' => ['required', 'string', 'max:100'],
        ], ['user_id.regex' => 'The user ID can only contain letters, numbers, "-" and "_".']);

        $userId = trim($data['user_id']);
        $known = DB::table('employees')->where('user_id', $userId)->whereNull('deleted_at')->exists()
            || DB::table('attendance_logs')->where('user_id', $userId)->exists();
        $result = $employees->save($userId, $data['name'], ! $known);

        return response()->json(['data' => $result], $result['status'] === 'added' ? 201 : 200);
    }

    /** DELETE /api/employees/{userId}?delete_punches=1 — remove a person from this website. */
    public function deleteEmployee(Request $request, EmployeeManager $employees, string $userId)
    {
        $result = $employees->delete($userId, $request->boolean('delete_punches'));
        if ($result === null) {
            return response()->json(['message' => "There is no employee #{$userId} to delete."], 404);
        }

        return response()->json(['data' => $result]);
    }

    /** PUT /api/attendance/day — set one person's In / Out times for one day (body as the Edit In / Out dialog). */
    public function editDay(Request $request, DayEditor $editor)
    {
        $data = $request->validate(AttendanceEditController::rules(), AttendanceEditController::messages());
        $token = $request->attributes->get('api_token');

        $result = $editor->save($data['user_id'], $data['date'], $data, $data['reason'], "API: {$token->name}");

        return response()->json(['data' => $result]);
    }

    /** GET /api/webhooks — the webhooks and whether each is on. */
    public function webhooks()
    {
        return response()->json(['data' => Webhook::orderBy('id')->get()->map(fn (Webhook $w) => $this->webhookJson($w))]);
    }

    /** PATCH /api/webhooks/{id} — turn a webhook on or off (body: active true/false). */
    public function setWebhookActive(Request $request, Webhook $webhook)
    {
        $data = $request->validate(['active' => ['required', 'boolean']]);
        $active = (bool) $data['active'];

        if ($webhook->active !== $active) {
            $webhook->update(['active' => $active]);
            ActivityLog::record('webhooks', 'webhook.updated', ($active ? 'Turned on' : 'Turned off')." the webhook \"{$webhook->name}\"",
                ['active' => ['from' => ! $active, 'to' => $active]], "webhook:{$webhook->id}");
        }

        return response()->json(['data' => $this->webhookJson($webhook)]);
    }

    private function webhookJson(Webhook $w): array
    {
        // The URL and secret are left out: they can hold passwords for the receiving system
        return ['id' => $w->id, 'name' => $w->name, 'active' => (bool) $w->active, 'events' => $w->events ?? []];
    }
}
