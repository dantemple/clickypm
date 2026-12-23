<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A saved chat from the Ask page. Private to the person who started it.
 *
 * @property int $id
 * @property int $team_id
 * @property int $user_id
 * @property string $title
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['team_id', 'user_id', 'title'])]
class AskConversation extends Model
{
    /**
     * How many of the latest turns go back to the model with a new question.
     */
    public const HISTORY = 30;

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<AskMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(AskMessage::class)->oldest()->oldest('id');
    }

    /**
     * The changes proposed anywhere in the chat.
     *
     * @return HasMany<AskAction, $this>
     */
    public function actions(): HasMany
    {
        return $this->hasMany(AskAction::class);
    }

    /**
     * One person's chats in one workspace.
     *
     * @param  Builder<AskConversation>  $query
     */
    public function scopeOf(Builder $query, User $user, Team $team): void
    {
        $query->where('user_id', $user->id)->where('team_id', $team->id);
    }

    /**
     * The latest turns as the model wants them, starting from a question.
     *
     * @return list<array{role: 'user'|'assistant', content: string}>
     */
    public function history(): array
    {
        $turns = $this->messages()
            ->select(['id', 'role', 'content'])
            ->reorder()
            ->latest()
            ->latest('id')
            ->limit(self::HISTORY)
            ->with('actions')
            ->get()
            ->reverse()
            // What became of each proposed change goes back with the reply
            // that proposed it, so the model knows what was and wasn't done.
            ->map(fn (AskMessage $message) => [
                'role' => $message->role,
                'content' => implode("\n\n", [$message->content, ...$message->actions->map->outcome()]),
            ])
            ->values()
            ->all();

        // A conversation has to open with the person, not with a reply.
        while ($turns !== [] && $turns[0]['role'] !== 'user') {
            array_shift($turns);
        }

        return array_values($turns);
    }
}
