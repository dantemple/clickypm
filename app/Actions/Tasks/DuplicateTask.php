<?php

namespace App\Actions\Tasks;

use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class DuplicateTask
{
    /**
     * Copy the work without carrying over assignments, dates or history.
     * Project copies supply their own mapping from old tags to new ones.
     *
     * @param  array<int,int>|null  $tagMap
     */
    public function handle(Task $source, Project $target, User $user, string $title, ?array $tagMap = null): Task
    {
        return DB::transaction(function () use ($source, $target, $user, $title, $tagMap) {
            $source->loadMissing(['tags', 'subtasks', 'customFieldValues']);
            $copy = $target->tasks()->create([
                ...$source->only(['description', 'priority', 'is_milestone']),
                'title' => $title,
                'created_by' => $user->id,
                'status_id' => $target->defaultStatus()->id,
                'position' => (int) $target->tasks()->withTrashed()->max('position') + 1,
            ]);

            $copy->tags()->attach(array_map(fn (int $id) => $tagMap === null ? $id : $tagMap[$id], $source->tags->modelKeys()));
            foreach ($source->customFieldValues as $field) {
                $copy->customFieldValues()->create($field->only(['custom_field_id', 'value']));
            }
            foreach ($source->subtasks as $subtask) {
                $copy->subtasks()->create($subtask->only(['title', 'position']));
            }

            return $copy;
        });
    }
}
