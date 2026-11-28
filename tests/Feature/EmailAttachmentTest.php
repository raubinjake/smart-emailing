<?php

namespace Tests\Feature;

use App\Jobs\SendBulkEmailJob;
use App\Mail\BulkEmailMessage;
use App\Models\EmailAttachment;
use App\Models\EmailBatch;
use App\Models\EmailLog;
use App\Models\SmtpSetting;
use App\Models\User;
use App\Services\DynamicMailerService;
use App\Support\AttachmentLimits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class EmailAttachmentTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['is_admin' => true]);
    }

    private function draftBatch(): EmailBatch
    {
        $batch = EmailBatch::factory()->create(['pending_count' => 1, 'total_emails' => 1]);
        EmailLog::factory()->create(['batch_id' => $batch->id, 'name' => 'Ada', 'email' => 'ada@example.com']);

        return $batch;
    }

    /** A real file on disk with the given bytes, as an upload. */
    private function upload(string $name, string $bytes, string $mime = 'application/octet-stream'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'att');
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, $mime, null, true);
    }

    private function send(EmailBatch $batch, array $attachments)
    {
        return $this->actingAs($this->admin)->post(route('batches.send', $batch), [
            'subject'     => 'Hello',
            'body'        => '<p>Hi {{ name }}</p>',
            'attachments' => $attachments,
        ]);
    }

    public function test_attachments_are_stored_and_round_trip_byte_for_byte(): void
    {
        Queue::fake();
        $batch = $this->draftBatch();

        // Over two parts' worth, with every byte value, so slicing and base64
        // boundaries are both exercised.
        $big   = str_repeat(implode('', array_map('chr', range(0, 255))), 5000); // 1.28 MB
        $small = "plain text\n";

        $this->send($batch, [
            $this->upload('brochure.pdf', $big, 'application/pdf'),
            $this->upload('notes.txt', $small, 'text/plain'),
        ])->assertRedirect(route('batches.show', $batch));

        Queue::assertPushed(SendBulkEmailJob::class, 1);

        $files = $batch->attachments()->get();
        $this->assertCount(2, $files);

        $this->assertSame('brochure.pdf', $files[0]->file_name);
        $this->assertSame(strlen($big), $files[0]->size);
        $this->assertSame(3, $files[0]->parts()->count());
        $this->assertSame($big, $files[0]->contents());

        $this->assertSame('notes.txt', $files[1]->file_name);
        $this->assertSame('text/plain', $files[1]->mime_type);
        $this->assertSame($small, $files[1]->contents());
    }

    public function test_sending_without_attachments_still_works(): void
    {
        Queue::fake();
        $batch = $this->draftBatch();

        $this->send($batch, [])->assertRedirect(route('batches.show', $batch));

        Queue::assertPushed(SendBulkEmailJob::class, 1);
        $this->assertDatabaseCount('email_attachments', 0);
    }

    public function test_a_disallowed_file_type_is_rejected_and_nothing_is_sent(): void
    {
        Queue::fake();
        $batch = $this->draftBatch();

        $this->send($batch, [$this->upload('setup.exe', 'MZ...')])
            ->assertSessionHasErrors('attachments.0');

        Queue::assertNothingPushed();
        $this->assertSame(EmailBatch::STATUS_DRAFT, $batch->fresh()->status);
        $this->assertDatabaseCount('email_attachments', 0);
    }

    public function test_too_many_files_are_rejected(): void
    {
        Queue::fake();
        $batch = $this->draftBatch();

        $files = [];
        for ($i = 0; $i <= AttachmentLimits::MAX_FILES; $i++) {
            $files[] = UploadedFile::fake()->create("f{$i}.pdf", 1);
        }

        $this->send($batch, $files)->assertSessionHasErrors('attachments');

        Queue::assertNothingPushed();
    }

    public function test_a_file_over_the_per_file_limit_is_rejected(): void
    {
        Queue::fake();
        $batch = $this->draftBatch();

        $this->send($batch, [UploadedFile::fake()->create('huge.pdf', AttachmentLimits::MAX_FILE_KB + 1)])
            ->assertSessionHasErrors('attachments.0');

        Queue::assertNothingPushed();
    }

    public function test_files_over_the_combined_limit_are_rejected(): void
    {
        Queue::fake();
        $batch = $this->draftBatch();

        $half = intdiv(AttachmentLimits::MAX_TOTAL_KB, 2) + 1;

        $this->send($batch, [
            UploadedFile::fake()->create('a.pdf', $half),
            UploadedFile::fake()->create('b.pdf', $half),
        ])->assertSessionHasErrors('attachments');

        Queue::assertNothingPushed();
        $this->assertSame(EmailBatch::STATUS_DRAFT, $batch->fresh()->status);
    }

    public function test_a_rejected_double_submit_stores_no_attachments(): void
    {
        Queue::fake();
        $batch = EmailBatch::factory()->create(['status' => EmailBatch::STATUS_PROCESSING]);

        $this->send($batch, [$this->upload('notes.txt', 'hi', 'text/plain')])
            ->assertSessionHas('error', 'This batch has already been sent.');

        $this->assertDatabaseCount('email_attachments', 0);
        $this->assertDatabaseCount('email_attachment_parts', 0);
    }

    public function test_deleting_a_batch_removes_its_attachments(): void
    {
        Queue::fake();
        $batch = $this->draftBatch();
        $this->send($batch, [$this->upload('notes.txt', 'hi', 'text/plain')]);

        $this->assertDatabaseCount('email_attachment_parts', 1);

        $this->actingAs($this->admin)->delete(route('batches.destroy', $batch));

        $this->assertDatabaseCount('email_attachments', 0);
        $this->assertDatabaseCount('email_attachment_parts', 0);
    }

    public function test_the_report_lists_the_attachments(): void
    {
        Queue::fake();
        $batch = $this->draftBatch();
        $this->send($batch, [$this->upload('price-list.pdf', 'x', 'application/pdf')]);

        $this->actingAs($this->admin)
            ->get(route('batches.show', $batch))
            ->assertOk()
            ->assertSee('price-list.pdf');
    }

    public function test_the_compose_page_offers_the_attachment_field(): void
    {
        $batch = $this->draftBatch();

        $this->actingAs($this->admin)
            ->get(route('batches.compose', $batch))
            ->assertOk()
            ->assertSee('name="attachments[]"', false)
            ->assertSee('enctype="multipart/form-data"', false);
    }

    public function test_the_job_attaches_every_stored_file_to_the_message(): void
    {
        Mail::fake();
        SmtpSetting::factory()->create();

        $batch = EmailBatch::factory()->create([
            'subject' => 'Hi', 'body' => '<p>Hi</p>',
            'total_emails' => 1, 'pending_count' => 1,
            'status' => EmailBatch::STATUS_PROCESSING,
        ]);
        $log = EmailLog::factory()->create(['batch_id' => $batch->id]);

        $file = EmailAttachment::create([
            'batch_id' => $batch->id, 'file_name' => 'notes.txt',
            'mime_type' => 'text/plain', 'size' => 5,
        ]);
        $file->parts()->create(['seq' => 0, 'data' => base64_encode('hello')]);

        (new SendBulkEmailJob($log->id))->handle(app(DynamicMailerService::class));

        Mail::assertSent(BulkEmailMessage::class, fn (BulkEmailMessage $mail) => $mail->hasAttachment(
            Attachment::fromData(fn () => 'hello', 'notes.txt')->withMime('text/plain'),
        ));
    }

    public function test_the_attachment_reaches_the_real_mime_message(): void
    {
        // Mail::fake() never builds a message; the array transport does, so
        // this proves the file is actually in what an SMTP server would get.
        $mail = new BulkEmailMessage('Hi', '<p>Hi</p>', [
            Attachment::fromData(fn () => 'hello', 'notes.txt')->withMime('text/plain'),
        ]);

        Mail::mailer('array')->to('ada@example.com')->send($mail);

        $sent     = Mail::mailer('array')->getSymfonyTransport()->messages()->first();
        $parts    = $sent->getOriginalMessage()->getAttachments();

        $this->assertCount(1, $parts);
        $this->assertSame('notes.txt', $parts[0]->getFilename());
        $this->assertSame('hello', $parts[0]->getBody());
        $this->assertSame('text/plain', $parts[0]->getMediaType() . '/' . $parts[0]->getMediaSubtype());
    }
}
