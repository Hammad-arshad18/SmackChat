<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** How printed letters look: one of HrSetting::LOOKS. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_settings', fn (Blueprint $table) => $table->string('letter_look', 12)->default('modern')->after('next_letter'));
    }

    public function down(): void
    {
        Schema::table('hr_settings', fn (Blueprint $table) => $table->dropColumn('letter_look'));
    }
};
