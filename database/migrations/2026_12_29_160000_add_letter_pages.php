<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What a printed letter has beside its text, what the AI is asked for a template, and the company's details for the head of its papers. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('letter_templates', function (Blueprint $table) {
            // What the AI is asked when someone starts from it. Null: a sentence made from its name.
            $table->text('prompt')->nullable()->after('body');
            // Places of the table of details, such as the job title. See LetterText::FACTS.
            $table->json('facts')->nullable()->after('prompt');
            // Whether the employee signs too.
            $table->boolean('countersign')->default(false)->after('facts');
        });

        // Encrypted: the table of details, whom it is to and who signs too, as they were when it was issued.
        Schema::table('letters', fn (Blueprint $table) => $table->text('page')->nullable()->after('body'));

        Schema::table('workspaces', fn (Blueprint $table) => $table->json('paper_details')->nullable()->after('logo_path'));
    }

    public function down(): void
    {
        Schema::table('workspaces', fn (Blueprint $table) => $table->dropColumn('paper_details'));
        Schema::table('letters', fn (Blueprint $table) => $table->dropColumn('page'));
        Schema::table('letter_templates', fn (Blueprint $table) => $table->dropColumn(['prompt', 'facts', 'countersign']));
    }
};
