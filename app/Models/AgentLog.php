<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One row per assistant request, so the admin dashboard can show how the agent is used. */
class AgentLog extends Model
{
    protected $fillable = ['user_id', 'is_guest', 'tool_count', 'tools', 'failed'];

    protected function casts(): array
    {
        return ['is_guest' => 'boolean', 'failed' => 'boolean'];
    }
}
