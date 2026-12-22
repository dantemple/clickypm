<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_documents', function (Blueprint $table) {
            $table->unsignedInteger('version')->default(1);
            $table->timestamp('version_uploaded_at')->nullable();
            $table->boolean('restricted')->default(false);
            $table->foreignId('restricted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('archived_at')->nullable();
            $table->softDeletes();
            $table->index('deleted_at');
            $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
        });
        Schema::create('document_members', function (Blueprint $table) {
            $table->foreignId('document_id')->constrained('project_documents')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['document_id', 'user_id']);
        });
        Schema::create('document_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained('project_documents')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->unique(['document_id', 'version']);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('disk');
            $table->string('path');
            $table->string('name');
            $table->string('mime_type')->nullable();
            $table->unsignedBigInteger('size');
            $table->date('expires_on')->nullable();
            $table->timestamp('uploaded_at')->nullable();
        });
        Schema::create('document_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->index()->constrained('project_documents')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_events');
        Schema::dropIfExists('document_versions');
        Schema::dropIfExists('document_members');
        Schema::table('project_documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('restricted_by');
            $table->dropConstrainedForeignId('deleted_by');
            $table->dropIndex(['deleted_at']);
            $table->dropColumn(['version', 'version_uploaded_at', 'restricted', 'archived_at', 'deleted_at']);
        });
    }
};
