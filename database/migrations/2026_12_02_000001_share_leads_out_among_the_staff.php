<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A lead now belongs to one member of staff, and remembers who contacted it.
 *
 * `assigned_to` is whose list the lead is on; new leads are handed out in turn
 * (see App\Services\LeadRotation). `contacted_by` is the login that moved it to
 * Contacted, which need not be the same person once a lead has been handed on.
 *
 * Two permissions come with it. They are granted from what each role already
 * holds, not by role name, so a custom role keeps behaving as it did:
 *   - leads.receive: every role that works leads today takes a turn.
 *   - leads.all: every role that already sees all students sees all leads.
 *
 * Leads that exist already are left unassigned, visible to leads.all only,
 * until `php artisan leads:distribute` shares them out.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('contacted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('contacted_at')->nullable();

            $table->index(['assigned_to', 'stage']);
        });

        $working = DB::table('role_permissions')->where('permission_key', 'leads.manage')->pluck('role_id');
        $seesAll = DB::table('role_permissions')->where('permission_key', 'scope.all')
            ->whereIn('role_id', $working)->pluck('role_id');

        foreach (['leads.receive' => $working, 'leads.all' => $seesAll] as $key => $roles) {
            foreach ($roles as $role) {
                DB::table('role_permissions')->insertOrIgnore([
                    'role_id' => $role,
                    'permission_key' => $key,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('role_permissions')->whereIn('permission_key', ['leads.receive', 'leads.all'])->delete();

        // The keys go first: MySQL uses the (assigned_to, stage) index to back
        // the assigned_to key, and refuses to drop it while the key stands.
        Schema::table('leads', function (Blueprint $table) {
            $table->dropForeign(['assigned_to']);
            $table->dropForeign(['contacted_by']);
        });

        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex(['assigned_to', 'stage']);
            $table->dropColumn(['assigned_to', 'contacted_by', 'contacted_at']);
        });
    }
};
