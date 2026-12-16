<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_builder_appearance_revisions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('sequence')->unique();
            $table->longText('payload');
            $table->char('digest', 64);
            $table->string('created_by', 191);
            $table->string('created_by_type');
            $table->timestamp('published_at');
        });
        Schema::create('site_builder_appearances', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->longText('draft');
            $table->unsignedBigInteger('write_version')->default(0);
            $table->uuid('current_revision_id')->nullable();
            $table->foreign('current_revision_id')->references('id')->on('site_builder_appearance_revisions')->restrictOnDelete();
            $table->timestamps();
        });
        Schema::create('site_builder_appearance_pages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('page_id')->unique()->constrained('site_builder_pages')->cascadeOnDelete();
            $table->string('mode', 16);
            $table->string('pending_mode', 16)->nullable();
            $table->uuid('revision_id')->nullable();
            $table->foreign('revision_id')->references('id')->on('site_builder_appearance_revisions')->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (DB::table('site_builder_appearances')->exists() || DB::table('site_builder_appearance_revisions')->exists() || DB::table('site_builder_appearance_pages')->exists()) {
            throw new RuntimeException('Appearance downgrade would discard published styles or page assignments. Restore a compatible backup or review a conversion first.');
        }
        Schema::drop('site_builder_appearance_pages');
        Schema::drop('site_builder_appearances');
        Schema::drop('site_builder_appearance_revisions');
    }
};
