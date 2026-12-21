<?php

namespace App\Http\Requests\Tasks;

use App\Enums\TaskPriority;
use App\Models\Project;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The tasks ticked in a project's List or Table view, and for an update the
 * one or more fields to set on all of them.
 */
class BulkTaskRequest extends FormRequest
{
    public const MAX_TASKS = 500;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $rules = [
            'ids' => ['required', 'array', 'max:'.self::MAX_TASKS],
            'ids.*' => ['integer', 'distinct'],
        ];

        if (! $this->isMethod('patch')) {
            return $rules;
        }

        /** @var Project $project */
        $project = $this->route('project');

        return [
            ...$rules,
            'status_id' => ['sometimes', 'integer', Rule::exists('statuses', 'id')->where('project_id', $project->id)],
            'priority' => ['sometimes', 'nullable', Rule::enum(TaskPriority::class)],
            'assignee_id' => ['sometimes', 'nullable', 'integer', Rule::exists('team_members', 'user_id')->where('team_id', $project->team_id)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'ids.max' => __('Select up to :max tasks at a time.'),
        ];
    }
}
