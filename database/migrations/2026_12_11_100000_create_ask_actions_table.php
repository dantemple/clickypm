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
        // A change the assistant has proposed in a chat: creating a task or
        // updating one. Nothing happens until the person confirms it.
        Schema::create('ask_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ask_conversation_id')->constrained()->cascadeOnDelete();
            // The reply that proposed it, once that reply has been saved.
            $table->foreignId('ask_message_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('type', 20);
            $table->json('payload');
            $table->string('status', 12)->default('pending');
            // The task it made or changed, once confirmed.
            $table->foreignId('task_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index('ask_conversation_id');
            $table->index('ask_message_id');
            $table->index('task_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ask_actions');
    }
};
