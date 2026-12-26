<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** How many messages one person sent the assistant on one day, and what the answers cost. */
class AssistantUsage extends Model
{
    protected $table = 'assistant_usage';

    protected $fillable = ['workspace_id', 'user_id', 'day', 'messages', 'input_tokens', 'output_tokens'];
}
