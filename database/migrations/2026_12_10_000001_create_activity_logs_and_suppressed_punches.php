<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Everything that happens in the system: who did what, and when.
        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('user_name', 100)->nullable();   // kept after the login is deleted
            $table->string('category', 20);
            $table->string('action', 50);
            $table->string('description', 500);
            $table->string('subject', 100)->nullable();
            $table->json('properties')->nullable();
            $table->string('ip', 45)->nullable();
            $table->dateTime('created_at');

            $table->index('created_at');
            $table->index(['category', 'created_at']);
            $table->index(['user_id', 'created_at']);
        });

        // Terminal punches an administrator removed or moved by hand. Syncs and re-uploads
        // from the terminal skip these, so a manual correction is never undone.
        Schema::create('suppressed_punches', function (Blueprint $table) {
            $table->string('user_id', 24);
            $table->dateTime('punch_time');
            $table->dateTime('created_at')->nullable();

            $table->primary(['user_id', 'punch_time']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('suppressed_punches');
        Schema::dropIfExists('activity_logs');
    }
};
