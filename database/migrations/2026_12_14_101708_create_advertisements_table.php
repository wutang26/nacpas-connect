<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('advertisements', function (Blueprint $table) {
            $table->id();

            // Tenant ownership and target location
            $table->foreignId('organization_id')
                ->nullable()
                ->constrained()
                ->nullOnDelete();

            $table->foreignId('site_id')
                ->nullable()
                ->constrained()
                ->nullOnDelete();

            // Advertiser information
            $table->string('advertiser_name', 150);
            $table->string('business_name', 150)->nullable();
            $table->string('contact_name', 150)->nullable();
            $table->string('contact_email', 150)->nullable();
            $table->string('contact_phone', 30)->nullable();

            // Advertisement content
            $table->string('title', 150);
            $table->string('message', 500);
            $table->string('image_path')->nullable();
            $table->string('logo_path')->nullable();
            $table->string('image_alt', 180)->nullable();
            $table->string('cta_text', 50)->nullable();
            $table->string('destination_url', 2048)->nullable();

            // Review and publication workflow
            $table->string('status', 30)->default('submitted');
            $table->boolean('is_active')->default(false);

            $table->foreignId('submitted_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->foreignId('reviewed_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->foreignId('approved_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->foreignId('published_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->text('review_notes')->nullable();
            $table->text('rejection_reason')->nullable();

            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('published_at')->nullable();

            // Campaign schedule
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();

            $table->unsignedInteger('sort_order')->default(0);

            $table->timestamps();

            $table->index(['organization_id', 'site_id']);
            $table->index(['site_id', 'status', 'is_active']);
            $table->index(['status', 'is_active', 'starts_at', 'ends_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('advertisements');
    }
};
