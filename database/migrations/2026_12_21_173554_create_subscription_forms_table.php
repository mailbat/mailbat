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
        Schema::create('subscription_forms', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('mailing_list_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('type');
            $table->string('heading');
            $table->text('description')->nullable();
            $table->string('button_label');
            $table->text('success_message')->nullable();
            $table->boolean('collects_names')->default(true);
            $table->string('redirect_url', 2048)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('submissions_count')->default(0);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('subscription_forms');
    }
};
