<?php

namespace App\Http\Controllers;

use App\TaskSection;
use App\WeeklyTask;
use Illuminate\Http\Request;

/**
 * Asana-style "Add section" on the task lists. Sections made on the
 * Hollywood or Pico view belong to that store; ones made on All Tasks show
 * everywhere. Deleting a section never deletes tasks: they drop back into
 * Today / This week.
 */
class TaskSectionController extends Controller
{
    public function store(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'store' => 'nullable|in:hollywood,pico,admin',
        ]);
        $section = TaskSection::create([
            'business_id' => $business_id,
            'name' => trim($data['name']),
            'store' => $data['store'] ?? null,
            'sort_order' => (int) TaskSection::where('business_id', $business_id)->max('sort_order') + 1,
            'created_by' => auth()->id(),
        ]);
        return response()->json(['success' => true, 'id' => $section->id]);
    }

    /** Drag-to-reorder: ids in their new top-to-bottom order. */
    public function reorder(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $ids = array_values(array_filter((array) $request->input('ids', []), 'is_numeric'));
        foreach ($ids as $i => $id) {
            TaskSection::where('business_id', $business_id)->where('id', (int) $id)->update(['sort_order' => $i * 10]);
        }
        return response()->json(['success' => true]);
    }

    public function update($id, Request $request)
    {
        $section = $this->find($id, $request);
        $data = $request->validate(['name' => 'required|string|max:120']);
        $section->name = trim($data['name']);
        $section->save();
        return response()->json(['success' => true]);
    }

    public function destroy($id, Request $request)
    {
        $section = $this->find($id, $request);
        if (!empty($section->system_key)) {
            return response()->json(['success' => false, 'msg' => 'Today and This week can be moved but not deleted.'], 422);
        }
        WeeklyTask::where('business_id', $section->business_id)
            ->where('task_section_id', $section->id)
            ->update(['task_section_id' => null]);
        $section->delete();
        return response()->json(['success' => true]);
    }

    /** Move a task into a section (or back to Today / This week with an empty section_id). */
    public function moveTask($taskId, Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $task = WeeklyTask::where('business_id', $business_id)->findOrFail($taskId);
        $sectionId = $request->input('section_id');
        if (!empty($sectionId)) {
            $target = TaskSection::where('business_id', $business_id)->findOrFail($sectionId);
            $sectionId = empty($target->system_key) ? $target->id : null;
            // High priority is a live section: dropping a task in makes it high,
            // dragging it back to Today / This week drops it to medium.
            if ($target->system_key === 'high') {
                $task->priority = 'high';
            } elseif (!empty($target->system_key) && $task->priority === 'high') {
                $task->priority = 'medium';
            }
        } else {
            $sectionId = null;
        }
        $task->task_section_id = $sectionId;
        $task->save();
        return response()->json(['success' => true]);
    }

    private function find($id, Request $request)
    {
        return TaskSection::where('business_id', $request->session()->get('user.business_id'))->findOrFail($id);
    }
}
