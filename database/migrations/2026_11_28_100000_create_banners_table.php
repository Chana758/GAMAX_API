<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Home page slides. The image holds no text: the title, badge and button are drawn
 * by the storefront on top of it, so they can be edited without a new picture.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('banners', function (Blueprint $table) {
            $table->id();
            $table->string('title', 120);              // "RTX 4070 *Ti*": the word in *stars* is shown in orange
            $table->string('subtitle')->nullable();
            $table->string('badge', 40)->nullable();   // small label above the title ("-15%", "New")
            $table->string('button_text', 30)->nullable();
            $table->string('link')->nullable();        // a page of this shop ("/category/laptops"), never another site
            $table->string('image');                   // desktop, 1920 x 800
            $table->string('mobile_image')->nullable(); // phones, 900 x 1200 (the desktop image is used if empty)
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamp('starts_at')->nullable(); // empty = shown now
            $table->timestamp('ends_at')->nullable();   // empty = no end
            $table->timestamps();

            $table->index(['is_active', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('banners');
    }
};
