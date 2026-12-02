<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('email')->nullable()->change();
            $table->string('phone', 16)->nullable()->unique();
            $table->string('father_name')->nullable();
            $table->string('surname')->nullable();
            $table->string('residence')->nullable();
            $table->date('birth_date')->nullable();
            $table->timestamp('phone_verified_at')->nullable();
        });

        Schema::create('pending_registrations', function (Blueprint $table) {
            $table->string('phone', 16)->primary();
            $table->string('name');
            $table->string('father_name');
            $table->string('surname');
            $table->string('residence');
            $table->date('birth_date');
            $table->string('password');
            $table->string('otp_hash', 64);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('expires_at');
            $table->dateTime('resend_after');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['phone']);
            $table->dropColumn(['phone', 'father_name', 'surname', 'residence', 'birth_date', 'phone_verified_at']);
        });

        // Phone accounts may have no email, so keep that column nullable on rollback.
        Schema::dropIfExists('pending_registrations');
    }
};
