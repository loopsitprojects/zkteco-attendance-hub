<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Existing tokens stay read-only until an admin turns write access on. */
    public function up(): void
    {
        Schema::table('api_tokens', function (Blueprint $table) {
            $table->boolean('can_write')->default(false)->after('prefix');
        });
    }

    public function down(): void
    {
        Schema::table('api_tokens', function (Blueprint $table) {
            $table->dropColumn('can_write');
        });
    }
};
