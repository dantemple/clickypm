<?php

namespace App\Actions\Projects;

use App\Actions\Tasks\DuplicateTask;
use App\Models\Project;
use App\Models\TaskDependency;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class DuplicateProject
{
    public function __construct(private DuplicateTask $duplicateTask) {}

    public function handle(Project $source, User $user, string $name): Project
    {
        return DB::transaction(function () use ($source, $user, $name) {
            $team = $source->team;
            $copy = $team->projects()->create([
                ...$source->only(['description', 'color']),
                'name' => $name,
                'created_by' => $user->id,
                'hidden_from_clients' => true,
                'position' => (int) $team->projects()->max('position') + 1,
            ]);
            foreach ($source->statuses as $status) {
                $copy->statuses()->create($status->only(['name', 'color', 'is_done', 'position']));
            }
            $copy->customFields()->attach($source->customFields->modelKeys());
            $tags = [];
            foreach ($source->tags as $tag) {
                $tags[$tag->id] = $copy->tags()->create($tag->only(['name', 'color']))->id;
            }
            foreach ($source->views as $view) {
                $settings = $view->settings;
                // The copy has no documents or document labels.
                unset($settings['library']['category'], $settings['library']['tags']);
                // The new tasks have no assignees or deadlines. Carrying
                // these filters across could hide the entire project.
                unset($settings['filters']['assignees'], $settings['filters']['due']);
                if (isset($settings['filters']['tags'])) {
                    $settings['filters']['tags'] = array_values(array_filter(array_map(
                        fn ($id) => $tags[$id] ?? null, $settings['filters']['tags'],
                    )));
                }
                $copy->views()->create([...$view->only(['name', 'type', 'position']), 'settings' => $settings]);
            }

            $ids = [];
            $tasks = $source->tasks()->where('needs_triage', false)->orderBy('position')->orderBy('id')
                ->with(['tags', 'subtasks', 'customFieldValues'])->get();
            foreach ($tasks as $task) {
                $ids[$task->id] = $this->duplicateTask->handle($task, $copy, $user, $task->title, $tags)->id;
            }
            foreach ($source->dependencies as $link) {
                if (isset($ids[$link->predecessor_id], $ids[$link->successor_id])) {
                    TaskDependency::create([
                        'predecessor_id' => $ids[$link->predecessor_id],
                        'successor_id' => $ids[$link->successor_id],
                        ...$link->only(['type', 'lag_days']),
                    ]);
                }
            }

            return $copy;
        });
    }
}
