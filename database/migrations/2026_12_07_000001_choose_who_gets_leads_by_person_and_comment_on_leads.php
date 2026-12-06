<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Two changes to leads.
 *
 * Who takes a turn at new leads is now chosen person by person, by the super
 * admin on the Staff page (`users.receives_leads`), instead of by role through
 * the `leads.receive` permission. Everyone in the rotation today is switched
 * on, so nothing changes on deploy until somebody edits the list; the
 * permission is then taken off every role.
 *
 * And a lead carries one comment, with who wrote it and when.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('receives_leads')->default(false);
        });

        $roles = DB::table('role_permissions')->where('permission_key', 'leads.receive')->pluck('role_id');
        DB::table('users')->where('is_active', true)->whereIn('role_id', $roles)->update(['receives_leads' => true]);
        DB::table('role_permissions')->where('permission_key', 'leads.receive')->delete();

        Schema::table('leads', function (Blueprint $table) {
            $table->text('comment')->nullable();
            $table->foreignId('commented_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('commented_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropForeign(['commented_by']);
        });
        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn(['comment', 'commented_by', 'commented_at']);
        });

        // Give the permission back to every role that has someone switched on.
        $roles = DB::table('users')->where('receives_leads', true)->distinct()->pluck('role_id');
        foreach ($roles as $role) {
            DB::table('role_permissions')->insertOrIgnore([
                'role_id' => $role, 'permission_key' => 'leads.receive',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('receives_leads');
        });
    }
};
