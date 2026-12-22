<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $action
 * @property CarbonImmutable $created_at
 * @property-read User|null $user
 */
#[Fillable(['action', 'user_id', 'created_at'])]
class DocumentEvent extends Model
{
    public $timestamps = false;

    /** @return BelongsTo<User,$this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }
}
