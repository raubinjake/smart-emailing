<?php

namespace App\Services;

use App\Jobs\SendBulkEmailJob;
use App\Models\EmailAttachment;
use App\Models\EmailBatch;
use App\Models\EmailLog;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Commits a draft batch: saves its message and queues one job per recipient.
 */
class BatchDispatchService
{
    private const SELECT_CHUNK = 500;

    /**
     * Raw bytes per stored attachment part. Base64 makes each row ~683 KB,
     * far under MySQL 5.7's default 4 MB max_allowed_packet.
     */
    private const PART_BYTES = 524288;

    /**
     * Save the message onto the batch and queue one job per pending recipient.
     *
     * The draft check and the flip to `processing` are a single conditional
     * UPDATE. Two concurrent requests (a double-submit, a refresh) both reach
     * the database, but InnoDB serialises them on the row: the first matches
     * `status = draft` and claims the batch, the second matches nothing and
     * throws. A read-then-write pair would let both pass the check and send
     * the whole list twice, which is not undoable.
     *
     * Attachments are written inside the same transaction as the claim and
     * before any job is queued, so a worker can never pick up a recipient
     * whose files are not stored yet, and a rejected double-submit stores
     * nothing.
     *
     * @param  EmailBatch           $batch        a batch in `draft` status
     * @param  string               $subject      the subject line, may contain `{{ name }}`
     * @param  string               $body         the HTML body, may contain `{{ name }}`
     * @param  array<UploadedFile>  $attachments  files sent with every message
     * @return int the number of jobs queued
     * @throws RuntimeException when the batch is not a draft
     */
    public function dispatch(EmailBatch $batch, string $subject, string $body, array $attachments = []): int
    {
        DB::transaction(function () use ($batch, $subject, $body, $attachments) {
            $claimed = EmailBatch::whereKey($batch->id)
                ->where('status', EmailBatch::STATUS_DRAFT)
                ->update([
                    'subject' => $subject,
                    'body'    => $body,
                    'status'  => EmailBatch::STATUS_PROCESSING,
                ]);

            if ($claimed === 0) {
                throw new RuntimeException('This batch has already been sent.');
            }

            foreach ($attachments as $file) {
                $this->storeAttachment($batch, $file);
            }
        });

        // Keep the passed-in instance in step with the row we just claimed.
        $batch->refresh();

        $queued = 0;

        $batch->logs()
            ->where('status', EmailLog::STATUS_PENDING)
            ->chunkById(self::SELECT_CHUNK, function ($logs) use (&$queued) {
                foreach ($logs as $log) {
                    SendBulkEmailJob::dispatch($log->id);
                    $queued++;
                }
            });

        // Completion is otherwise only ever set by a job's settle(); with no
        // jobs queued the batch would sit at `processing` forever, telling the
        // admin work is in flight when there is nothing to wait for.
        if ($queued === 0) {
            $batch->update(['status' => EmailBatch::STATUS_COMPLETED]);
        }

        return $queued;
    }

    /**
     * Save one uploaded file against the batch, sliced into base64 parts.
     *
     * @param  EmailBatch    $batch  the batch being sent
     * @param  UploadedFile  $file   a validated upload
     */
    private function storeAttachment(EmailBatch $batch, UploadedFile $file): void
    {
        $attachment = EmailAttachment::create([
            'batch_id'  => $batch->id,
            'file_name' => mb_substr($file->getClientOriginalName(), 0, 191),
            'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
            'size'      => (int) $file->getSize(),
        ]);

        $handle = fopen($file->getRealPath(), 'rb');

        if ($handle === false) {
            throw new RuntimeException("Could not read the attachment {$file->getClientOriginalName()}.");
        }

        try {
            $seq = 0;

            while (! feof($handle)) {
                $chunk = fread($handle, self::PART_BYTES);

                if ($chunk === false || $chunk === '') {
                    break;
                }

                $attachment->parts()->create(['seq' => $seq++, 'data' => base64_encode($chunk)]);
            }
        } finally {
            fclose($handle);
        }
    }
}
