<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Licence server side: which site each Envato purchase code is activated on. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('license_activations', function (Blueprint $table) {
            $table->id();
            $table->string('purchase_code', 64)->unique();
            $table->string('domain');
            $table->string('buyer')->nullable();
            $table->string('license_type')->nullable();
            $table->timestamp('supported_until')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('license_activations');
    }
};
