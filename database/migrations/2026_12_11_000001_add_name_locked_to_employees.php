<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Names typed on the website win over the name the terminal reports. */
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->boolean('name_locked')->default(false)->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn('name_locked');
        });
    }
};
