<?php

namespace App\Http\Controllers;

use App\Services\AttendanceStore;
use App\Services\DayEditor;
use App\Services\MonthlyReportBuilder;
use Illuminate\Http\Request;

/**
 * Manual In / Out times for one person on one day (administrators only).
 * The four boxes match the Monthly Report: In, Out, In 2 and Out 2.
 */
class AttendanceEditController extends Controller
{
    /** The day's punches, and the In / Out values the report shows for them. */
    public function show(Request $request, AttendanceStore $store, MonthlyReportBuilder $reports)
    {
        $data = $request->validate([
            'user_id' => ['required', 'string', 'max:24'],
            'date' => ['required', 'date_format:Y-m-d'],
        ]);
        $punches = $store->dayPunches($data['user_id'], $data['date']);

        return response()->json([
            'user_id' => $data['user_id'],
            'name' => $reports->employeeOptions()[$data['user_id']] ?? null,
            'date' => $data['date'],
            'punches' => array_map(fn ($p) => ['time' => substr($p['time'], 11, 5), 'source' => $p['source'], 'method' => $p['method']], $punches),
            'fields' => DayEditor::fieldsFor(array_map(fn ($p) => substr($p['time'], 11, 5), $punches)),
        ]);
    }

    public function update(Request $request, DayEditor $editor)
    {
        $data = $request->validate(self::rules(), self::messages());

        $result = $editor->save($data['user_id'], $data['date'], $data, $data['reason'], $request->user()->name);

        return back()->with('success', $result['message']);
    }

    /** Shared with the write API. */
    public static function rules(): array
    {
        return [
            'user_id' => ['required', 'string', 'max:24'],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'in' => ['nullable', 'date_format:H:i'],
            'out' => ['nullable', 'date_format:H:i'],
            'in_2' => ['nullable', 'date_format:H:i'],
            'out_2' => ['nullable', 'date_format:H:i'],
            'reason' => ['required', 'string', 'max:255'],
        ];
    }

    public static function messages(): array
    {
        return [
            'date.before_or_equal' => 'You can only edit today or earlier days.',
            'reason.required' => 'Give a reason for the change. It is saved in the activity log.',
        ];
    }
}
