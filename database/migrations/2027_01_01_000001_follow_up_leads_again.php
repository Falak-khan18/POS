<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * For the Follow up now list on the Leads screen (Lead::scopeDue()).
 *
 * `followed_up_at` is when somebody last messaged or called the lead again.
 * The settings hold the latest news to tell earlier leads (a new course, batch
 * or discount) and when it was announced, which puts them back on the list.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->timestamp('followed_up_at')->nullable();
        });
        Schema::table('settings', function (Blueprint $table) {
            $table->text('lead_news_message')->nullable();
            $table->timestamp('lead_news_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('leads', fn (Blueprint $table) => $table->dropColumn('followed_up_at'));
        Schema::table('settings', fn (Blueprint $table) => $table->dropColumn(['lead_news_message', 'lead_news_at']));
    }
};
