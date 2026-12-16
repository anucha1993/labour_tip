<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Keeps the arguments the AI assistant sent to each tool and what the tool applied (conditions / warnings),
 * so MasterAdmin can see in the chat log why an answer came out the way it did.
 */
class AddToolCallsToAiChatLogsTable extends Migration
{
    public function up()
    {
        Schema::table('ai_chat_logs', function (Blueprint $table) {
            $table->json('tool_calls')->nullable()->after('tools_used')->comment('[{tool, args, result:{total, conditions, warnings...}}]');
        });
    }

    public function down()
    {
        Schema::table('ai_chat_logs', function (Blueprint $table) {
            $table->dropColumn('tool_calls');
        });
    }
}
