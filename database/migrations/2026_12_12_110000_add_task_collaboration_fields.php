<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comments', function (Blueprint $table) {
            $table->json('screenshots')->nullable();
        });
        Schema::table('tasks', function (Blueprint $table) {
            $table->foreignId('source_comment_id')->nullable()->index()->constrained('comments')->nullOnDelete();
            $table->json('approval')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('source_comment_id');
            $table->dropColumn('approval');
        });
        Schema::table('comments', function (Blueprint $table) {
            $table->dropColumn('screenshots');
        });
    }
};
