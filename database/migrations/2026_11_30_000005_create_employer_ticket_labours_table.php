<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A ticket can be about several workers (employer picks many in the form). employer_tickets.labour_id keeps
 * the first one for lists / filters; this pivot holds the full set.
 */
class CreateEmployerTicketLaboursTable extends Migration
{
    public function up()
    {
        if (! Schema::hasTable('employer_ticket_labours')) {
            Schema::create('employer_ticket_labours', function (Blueprint $table) {
                $table->unsignedBigInteger('ticket_id');
                $table->unsignedBigInteger('labour_id');
                $table->primary(['ticket_id', 'labour_id']);
                $table->index('labour_id');
            });
            if (Schema::hasTable('employer_tickets')) {
                DB::table('employer_tickets')->whereNotNull('labour_id')->orderBy('id')->each(function ($t) {
                    DB::table('employer_ticket_labours')->insertOrIgnore(['ticket_id' => $t->id, 'labour_id' => $t->labour_id]);
                });
            }
        }
    }

    public function down()
    {
        Schema::dropIfExists('employer_ticket_labours');
    }
}
