<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Passkeys\Passkeys;

return new class() extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $userModel = class_exists(Passkeys::class)
            ? Passkeys::userModel()
            : config('auth.providers.users.model');

        Schema::create('passkeys', function (Blueprint $table) use ($userModel) {
            $table->id();
            if (is_string($userModel) && class_exists($userModel)) {
                $table->foreignIdFor($userModel, 'user_id')->constrained()->cascadeOnDelete();
            } else {
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            }
            $table->string('name');
            $table->string('credential_id')->unique();
            $table->json('credential');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->index('user_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('passkeys');
    }
};
