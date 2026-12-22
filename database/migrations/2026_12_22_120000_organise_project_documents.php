<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_labels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('kind');
            $table->string('name', 60);
            $table->string('color', 7);
            $table->string('icon')->nullable();
            $table->timestamps();
            $table->unique(['project_id', 'kind', 'name']);
        });
        Schema::table('project_documents', function (Blueprint $table) {
            $table->string('display_name')->nullable();
            $table->foreignId('category_id')->nullable()->index()->constrained('document_labels')->nullOnDelete();
            $table->date('expires_on')->nullable()->index();
            $table->foreignId('remind_user_id')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->unsignedSmallInteger('remind_days')->nullable();
            $table->timestamp('reminded_at')->nullable();
        });
        Schema::create('document_tags', function (Blueprint $table) {
            $table->foreignId('document_id')->constrained('project_documents')->cascadeOnDelete();
            $table->foreignId('tag_id')->index()->constrained('document_labels')->cascadeOnDelete();
            $table->primary(['document_id', 'tag_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_tags');
        Schema::table('project_documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('category_id');
            $table->dropConstrainedForeignId('remind_user_id');
            $table->dropColumn(['display_name', 'expires_on', 'remind_days', 'reminded_at']);
        });
        Schema::dropIfExists('document_labels');
    }
};
