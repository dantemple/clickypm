<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // A chat on the Ask page. Each belongs to the person who started it
        // and to one workspace, and goes when either does.
        Schema::create('ask_conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->timestamps();

            // Recent chats are listed per person per workspace, newest first.
            $table->index(['user_id', 'team_id', 'updated_at']);
        });

        Schema::create('ask_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ask_conversation_id')->constrained()->cascadeOnDelete();
            $table->string('role', 10);
            $table->text('content');
            $table->timestamps();

            $table->index('ask_conversation_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ask_messages');
        Schema::dropIfExists('ask_conversations');
    }
};
