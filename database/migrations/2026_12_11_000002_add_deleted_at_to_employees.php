<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Employees deleted on the website stay hidden until added again or re-enrolled on the terminal. */
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dateTime('deleted_at')->nullable()->after('on_device');
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn('deleted_at');
        });
    }
};
