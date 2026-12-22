<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_documents', function (Blueprint $table) {
            $table->uuid('link_id')->nullable()->unique();
            $table->timestamp('link_expires_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('project_documents', function (Blueprint $table) {
            $table->dropUnique(['link_id']);
            $table->dropColumn(['link_id', 'link_expires_at']);
        });
    }
};
