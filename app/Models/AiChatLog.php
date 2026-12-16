<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * One question → answer exchange with the AI assistant (table ai_chat_logs).
 */
class AiChatLog extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'user_id', 'conversation_id', 'question', 'answer', 'tools_used', 'tool_calls', 'reports',
        'prompt_tokens', 'completion_tokens', 'duration_ms', 'status', 'error', 'ip', 'created_at', 'rating', 'feedback',
    ];

    protected $casts = [
        'tools_used' => 'array',
        'tool_calls' => 'array',
        'reports' => 'array',
        'prompt_tokens' => 'integer',
        'completion_tokens' => 'integer',
        'duration_ms' => 'integer',
        'rating' => 'integer',
        'created_at' => 'datetime',
    ];

    private static ?bool $hasToolCalls = null;

    /** The tool_calls column arrived in migration 2026_12_16_000001; logging must not break before it runs. */
    public static function hasToolCalls(): bool
    {
        if (self::$hasToolCalls === null) {
            try {
                self::$hasToolCalls = Schema::hasColumn('ai_chat_logs', 'tool_calls');
            } catch (\Throwable $e) {
                self::$hasToolCalls = false;
            }
        }

        return self::$hasToolCalls;
    }

    public static function forgetHasToolCalls(): void
    {
        self::$hasToolCalls = null;
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function scopeOk($q)
    {
        return $q->where('status', 'ok');
    }

    public function totalTokens(): int
    {
        return $this->prompt_tokens + $this->completion_tokens;
    }
}
