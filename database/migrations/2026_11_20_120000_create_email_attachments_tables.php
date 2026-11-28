<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Files attached to a batch's message, stored in the database.
 *
 * Not on disk: on a serverless host (Vercel) the filesystem is per-instance,
 * so a file saved by the request that queues the batch is invisible to the
 * later request that drains the queue, and every recipient would fail.
 *
 * The bytes are split across `email_attachment_parts` rows (base64, about
 * 700 KB each) so no single INSERT approaches MySQL's `max_allowed_packet`,
 * which defaults to 4 MB on 5.7. longText + base64 also behaves identically on
 * MySQL, MariaDB and SQLite, where binary columns do not.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('batch_id')->constrained('email_batches')->cascadeOnDelete();
            $table->string('file_name');
            $table->string('mime_type');
            $table->unsignedInteger('size');
            $table->timestamps();

            $table->index('batch_id');
        });

        Schema::create('email_attachment_parts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attachment_id')->constrained('email_attachments')->cascadeOnDelete();
            $table->unsignedInteger('seq');
            $table->longText('data');

            $table->unique(['attachment_id', 'seq']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_attachment_parts');
        Schema::dropIfExists('email_attachments');
    }
};
