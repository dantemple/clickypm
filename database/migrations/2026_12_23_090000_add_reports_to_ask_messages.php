<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ask_messages', function (Blueprint $table) {
            $table->json('reports')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ask_messages', function (Blueprint $table) {
            $table->dropColumn('reports');
        });
    }
};
