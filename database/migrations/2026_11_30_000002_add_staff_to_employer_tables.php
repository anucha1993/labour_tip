<?php

use App\Support\Permissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Staff view of the employer portal: admin users (MasterAdmin, or anyone with company.portal_view)
 * log in with their admin account and pick any company. Their tokens / access logs point at users.id
 * instead of company_users.id and carry the company currently being viewed.
 */
class AddStaffToEmployerTables extends Migration
{
    public function up()
    {
        if (Schema::hasTable('employer_tokens') && ! Schema::hasColumn('employer_tokens', 'user_id')) {
            Schema::table('employer_tokens', function (Blueprint $table) {
                $table->unsignedBigInteger('user_id')->nullable()->index()->after('company_user_id');
                $table->unsignedInteger('company_id')->nullable()->after('user_id');
            });
            $this->nullable('employer_tokens');
        }
        if (Schema::hasTable('employer_access_logs') && ! Schema::hasColumn('employer_access_logs', 'user_id')) {
            Schema::table('employer_access_logs', function (Blueprint $table) {
                $table->unsignedBigInteger('user_id')->nullable()->index()->after('company_user_id');
            });
            $this->nullable('employer_access_logs');
        }
        Permissions::forget();
    }

    public function down()
    {
        if (Schema::hasColumn('employer_tokens', 'user_id')) {
            Schema::table('employer_tokens', function (Blueprint $table) {
                $table->dropColumn(['user_id', 'company_id']);
            });
        }
        if (Schema::hasColumn('employer_access_logs', 'user_id')) {
            Schema::table('employer_access_logs', function (Blueprint $table) {
                $table->dropColumn('user_id');
            });
        }
        if (Schema::hasTable('role_permissions')) {
            DB::table('role_permissions')->where('permission', 'company.portal_view')->delete();
        }
        Permissions::forget();
    }

    /** company_user_id becomes optional (staff rows have none). Raw SQL: no doctrine/dbal here; SQLite tables are created nullable already. */
    private function nullable(string $table): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE `$table` MODIFY `company_user_id` BIGINT UNSIGNED NULL");
        }
    }
}
