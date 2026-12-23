<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One role of a user (App\Auth\Role).
 *
 * @property string $user_uuid
 * @property string $role
 */
class UserRole extends Model
{
    protected $fillable = ['role'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_uuid', 'uuid');
    }
}
