<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Create the `conversion_histories` table — metadata-only activity log for all
 * four converter tools (word_to_pdf, pdf_to_word, image_to_pdf, qr_generator).
 *
 * DELETION POLICY — nullOnDelete():
 *   `user_id` is nullable and uses ->nullOnDelete(). The owner user-deletion
 *   flow (Owner\UserManagementController::destroy()) calls $user->delete()
 *   inside a try/catch(QueryException) that PRESERVES the account on DB error.
 *   A restrict/cascade FK would either make that delete throw (breaking the
 *   "account preserved" behaviour and its tests) or wipe the user's history.
 *   nullOnDelete lets the delete succeed while history survives with
 *   user_id = null (shown as a removed/unknown user in the owner view).
 *
 * PRIVACY:
 *   This table NEVER stores uploaded file contents, extracted document text,
 *   QR payloads/URLs/text, credentials, or absolute server filesystem paths.
 *   Filenames are stored as basename() only. error_message holds a short,
 *   sanitized, generic string — never raw exception messages or stack traces.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversion_histories', function (Blueprint $table) {
            $table->id();

            // Attribution. Nullable + nullOnDelete so user deletion never throws
            // and history is preserved (see class docblock).
            $table->foreignId('user_id')
                ->nullable()
                ->constrained()
                ->nullOnDelete();

            $table->string('tool');
            $table->string('original_filename')->nullable();
            $table->string('output_filename')->nullable();
            $table->string('status');
            $table->unsignedBigInteger('file_size')->nullable();
            $table->unsignedBigInteger('output_size')->nullable();
            $table->unsignedInteger('image_count')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamps();

            // foreignId()->constrained() already indexes user_id; the rest are
            // explicit for the owner/user filters and ordering.
            $table->index('tool');
            $table->index('status');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversion_histories');
    }
};
