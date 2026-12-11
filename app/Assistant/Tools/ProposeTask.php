<?php

namespace App\Assistant\Tools;

use App\Assistant\ProposalTool;
use App\Models\AskAction;
use App\Models\Team;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Proposes a new task for the person to confirm.
 */
class ProposeTask extends ProposalTool
{
    public function name(): string
    {
        return 'create_task';
    }

    public function type(): string
    {
        return AskAction::CREATE_TASK;
    }

    public function description(): string
    {
        return 'Propose creating a task in a project. This does not create it: the person is shown a card with the details and the task is only made if they confirm. '
            .'Use it only when the person has asked for a task to be created. Call it once per task.';
    }

    public function properties(): array
    {
        return [
            'project' => ['type' => 'string', 'description' => 'The project\'s key such as WEB, or its name.'],
            ...$this->fieldProperties(),
        ];
    }

    public function required(): array
    {
        return ['project', 'title'];
    }

    public function rules(): array
    {
        return [
            'project' => ['required', 'string', 'max:100'],
            ...$this->fieldRules(),
            'title' => ['required', 'string', 'min:1', 'max:255'],
        ];
    }

    protected function handle(User $user, Team $team, array $input): array
    {
        $projects = $this->matchingProjects($user, $team, $input['project']);

        if ($projects->count() > 1) {
            throw ValidationException::withMessages([
                'project' => "More than one project matches \"{$input['project']}\": ".$projects->map(fn ($project) => "{$project->key} ({$project->name})")->join(', ').'. Ask which one.',
            ]);
        }

        $project = $projects->first();

        return [
            'project_id' => $project->id,
            'fields' => $this->fields($user, $team, $project, $input),
        ];
    }
}
