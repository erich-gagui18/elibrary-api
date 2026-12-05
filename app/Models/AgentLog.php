<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One row per assistant question. It feeds the admin dashboard AND the daily usage limit:
 * the limit counts today's rows of one user or guest session where failed = false.
 */
class AgentLog extends Model
{
    protected $fillable = [
        'user_id', 'guest_session_id', 'ip', 'is_guest', 'tool_count', 'tools', 'failed', 'out_of_scope',
    ];

    protected function casts(): array
    {
        return ['is_guest' => 'boolean', 'failed' => 'boolean', 'out_of_scope' => 'boolean'];
    }
}
