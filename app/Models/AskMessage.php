<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One turn of a saved chat: a question, or the assistant's answer to it.
 *
 * @property int $id
 * @property int $ask_conversation_id
 * @property 'user'|'assistant' $role
 * @property string $content
 * @property list<array<string,mixed>>|null $reports
 */
#[Fillable(['role', 'content', 'reports'])]
class AskMessage extends Model
{
    protected function casts(): array
    {
        return ['reports' => 'array'];
    }

    /**
     * @return BelongsTo<AskConversation, $this>
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AskConversation::class, 'ask_conversation_id');
    }

    /**
     * The changes this reply proposed.
     *
     * @return HasMany<AskAction, $this>
     */
    public function actions(): HasMany
    {
        return $this->hasMany(AskAction::class)->orderBy('id');
    }
}
