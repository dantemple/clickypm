<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_documents', function (Blueprint $table) {
            $table->string('renewal_mode', 10)->default('email');
            $table->text('notes')->nullable();
        });

        // Keep a record even if a task is deleted. Re-running the scheduler
        // must never recreate a task that the team deliberately removed.
        Schema::create('document_renewals', function (Blueprint $table) {
            $table->foreignId('document_id')->constrained('project_documents')->cascadeOnDelete();
            $table->date('expires_on');
            $table->foreignId('task_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->primary(['document_id', 'expires_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_renewals');
        Schema::table('project_documents', function (Blueprint $table) {
            $table->dropColumn(['renewal_mode', 'notes']);
        });
    }
};
