<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class WeeklyTask extends Model
{
    protected $table = 'weekly_tasks';
    protected $guarded = ['id'];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'repeat_daily' => 'boolean',
        'repeat_weekly' => 'boolean',
        'requires_photo' => 'boolean',
        'no_due_date' => 'boolean',
        'last_reset_date' => 'date',
        'photo_confirmed_at' => 'datetime',
    ];

    public function creator()
    {
        return $this->belongsTo(\App\User::class, 'created_by');
    }

    public function startedBy()
    {
        return $this->belongsTo(\App\User::class, 'started_by');
    }

    public function completedBy()
    {
        return $this->belongsTo(\App\User::class, 'completed_by');
    }

    public function photoConfirmedBy()
    {
        return $this->belongsTo(\App\User::class, 'photo_confirmed_by');
    }

    /** Everyone assigned to work on this task. */
    /** Followers who help without owning the task (Asana-style). */
    public function collaborators()
    {
        return $this->belongsToMany(\App\User::class, 'task_collaborators', 'task_id', 'user_id')
            ->withTimestamps();
    }

    public function assignees()
    {
        return $this->belongsToMany(\App\User::class, 'task_assignees', 'task_id', 'user_id')
            ->withTimestamps();
    }

    /** The original "repeat daily" task this instance was generated from, if any. */
    public function repeatRoot()
    {
        return $this->belongsTo(\App\WeeklyTask::class, 'repeat_of');
    }

    /** The project this task belongs to, if any. */
    public function project()
    {
        return $this->belongsTo(\App\Project::class, 'project_id');
    }

    /** Progress notes the assignee(s) posted while working this task, newest first. */
    public function notes()
    {
        return $this->hasMany(\App\TaskNote::class, 'weekly_task_id')->latest();
    }
}
