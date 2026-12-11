<?php

namespace App\Assistant\Tools;

use App\Actions\Search\SearchWorkspace;
use App\Assistant\Tool;
use App\Models\Task;
use App\Models\Team;
use App\Models\User;

/**
 * The same search as the command palette: a phrase anywhere in project
 * names, task titles and descriptions, or comments.
 */
class SearchText extends Tool
{
    public function __construct(private SearchWorkspace $search) {}

    public function name(): string
    {
        return 'search_text';
    }

    public function description(): string
    {
        return 'Find projects, tasks and comments that contain a word or short phrase (a plain "contains" match, not a meaning-based search). '
            .'Use it when the question is about a topic rather than a filter, such as "anything about the invoice bug". '
            .'Try a single distinctive word first; long phrases rarely match.';
    }

    public function properties(): array
    {
        return [
            'phrase' => ['type' => 'string', 'description' => 'The word or phrase to look for, at least 2 characters.'],
        ];
    }

    public function required(): array
    {
        return ['phrase'];
    }

    public function rules(): array
    {
        return [
            'phrase' => ['required', 'string', 'min:'.SearchWorkspace::MIN_LENGTH, 'max:100'],
        ];
    }

    protected function handle(User $user, Team $team, array $input): array
    {
        $results = $this->search->handle($user, $team, $input['phrase'], 15);

        // Comment results carry their task's id but not its number.
        $numbers = Task::query()->whereKey(array_column(array_column($results['comments'], 'task'), 'id'))->pluck('number', 'id');

        return [
            'projects' => array_map(fn (array $project) => [
                'key' => $project['key'],
                'name' => $project['name'],
                'description' => $project['description'],
            ], $results['projects']),
            'tasks' => array_map(fn (array $task) => [
                'key' => $task['project']['key'].'-'.$task['number'],
                'title' => $task['title'],
                'project' => $task['project']['name'],
                'status' => $task['status']['name'],
                'done' => $task['completed_at'] !== null,
            ], $results['tasks']),
            'comments' => array_map(fn (array $comment) => [
                'task' => $comment['project']['key'].'-'.($numbers[$comment['task']['id']] ?? '?'),
                'task_title' => $comment['task']['title'],
                'by' => $comment['user']['name'] ?? null,
                'snippet' => $comment['snippet'],
            ], $results['comments']),
        ];
    }
}
