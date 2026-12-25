<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Where the photo is kept: this server, or the R2 bucket once its keys are set.
        Schema::table('users', function (Blueprint $table) {
            $table->string('avatar_disk', 16)->default('local')->after('avatar_path');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('avatar_disk');
        });
    }
};
