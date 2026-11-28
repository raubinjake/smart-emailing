@extends('layouts.app')

@section('title', 'Compose')
@section('shell-class', 'shell--wide-form')

@section('content')
    @use('App\Support\AttachmentLimits')
    @php
        $nothingToSend = $batch->pending_count === 0;
        $fileLimit     = AttachmentLimits::fileBytes();
        $totalLimit    = AttachmentLimits::totalBytes();
    @endphp

    <div class="page-head">
        <div>
            <span class="eyebrow">Batch</span>
            <h1 class="page-head__title">Compose the message</h1>
            <p class="page-head__sub">Written once, sent to every queued recipient in this file.</p>
        </div>
        <div class="page-head__actions">
            <a href="{{ route('batches.index') }}" class="btn btn--sm">Back to batches</a>
        </div>
    </div>

    <div class="panel">
        <div class="compose-head">
            <div>
                <span class="eyebrow">Source file</span>
                <p class="filename">{{ $batch->file_name }}</p>
            </div>
            <div class="compose-count {{ $nothingToSend ? 'compose-count--zero' : '' }}">
                <span class="sr-only">Matching Records: {{ $batch->pending_count }}</span>
                <strong aria-hidden="true">{{ $batch->pending_count }}</strong>
                <span aria-hidden="true">Matching Records</span>
            </div>
        </div>

        <div class="panel__body">
            @if ($batch->failed_count > 0)
                <div class="notice notice--warn">
                    <div class="notice__body">
                        <strong>{{ $batch->failed_count }} {{ \Illuminate\Support\Str::plural('row', $batch->failed_count) }} rejected before the send.</strong>
                        Their addresses failed syntax validation, so they stay out of the queue
                        and appear in the report as failed.
                    </div>
                </div>
            @endif

            @if ($nothingToSend)
                <div class="notice notice--bad">
                    <div class="notice__body">
                        <strong>Nothing to send.</strong>
                        No rows in this file could be read, so there are no recipients to email.
                        The most likely cause is that the column headings were not
                        <code>name</code> and <code>email</code> &mdash; those exact headings are required.
                        <a href="{{ route('batches.index') }}">Go back and upload the file again</a>
                        once the headings are fixed.
                    </div>
                </div>
            @endif

            <form method="POST" action="{{ route('batches.send', $batch) }}" enctype="multipart/form-data"
                  id="compose-form">
                @csrf

                <div class="field">
                    <label for="subject" class="field__label">Subject</label>
                    <input type="text" class="input" id="subject" name="subject"
                           value="{{ old('subject', $batch->subject) }}" required>
                </div>

                <div class="field">
                    <label for="body" class="field__label">Message</label>
                    <textarea class="textarea" id="body" name="body" rows="12">{{ old('body', $batch->body) }}</textarea>
                    <p class="token-hint">
                        Use @{{ name }} anywhere in the subject or message and it is replaced with
                        each recipient's name.
                    </p>
                </div>

                <div class="field">
                    <label for="attachments" class="field__label">Attachments (optional)</label>
                    <input type="file" class="input" id="attachments" name="attachments[]" multiple
                           accept="{{ collect(AttachmentLimits::EXTENSIONS)->map(fn ($e) => '.' . $e)->implode(',') }}"
                           data-max-files="{{ AttachmentLimits::MAX_FILES }}"
                           data-max-file="{{ $fileLimit }}"
                           data-max-total="{{ $totalLimit }}">
                    <p class="field__hint">
                        Sent to every recipient. Up to {{ AttachmentLimits::MAX_FILES }} files,
                        {{ AttachmentLimits::human($fileLimit) }} each,
                        {{ AttachmentLimits::human($totalLimit) }} combined.
                        PDF, Office documents, images, text and ZIP.
                    </p>
                    <p class="field__hint field__hint--error" id="attachments-error" role="alert" hidden></p>
                </div>

                <div class="form-actions">
                    <button type="submit" class="btn btn--primary btn--lg"
                            @disabled($nothingToSend)>
                        SEND BULK EMAIL
                    </button>
                    <span class="small muted">
                        @if ($nothingToSend)
                            No queued recipients &mdash; sending is unavailable for this file.
                        @else
                            Queues {{ number_format($batch->pending_count) }}
                            {{ \Illuminate\Support\Str::plural('message', $batch->pending_count) }} on the active relay.
                        @endif
                    </span>
                </div>
            </form>
        </div>
    </div>
@endsection

@push('scripts')
    <script src="{{ asset('vendor/tinymce/tinymce.min.js') }}"></script>
    <script>
        tinymce.init({
            selector: '#body',
            license_key: 'gpl',
            height: 400,
            menubar: false,
            plugins: 'lists link image code table',
            toolbar: 'undo redo | blocks | bold italic forecolor | alignleft aligncenter alignright alignjustify | bullist numlist outdent indent | link image | code',
            content_style: "body { font-family: 'Instrument Sans', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif; font-size: 14px; line-height: 1.5; color: #0F172A; }",
        });

        // Check attachment sizes before upload: a request over PHP's
        // post_max_size is discarded whole, and the admin would lose the
        // message they just wrote. The server re-validates regardless.
        (function () {
            const input = document.getElementById('attachments');
            const error = document.getElementById('attachments-error');
            const form  = document.getElementById('compose-form');
            const maxFiles = Number(input.dataset.maxFiles);
            const maxFile  = Number(input.dataset.maxFile);
            const maxTotal = Number(input.dataset.maxTotal);
            const human = (b) => b >= 1048576
                ? (Math.round(b / 104857.6) / 10) + ' MB'
                : Math.max(1, Math.round(b / 1024)) + ' KB';

            function problem() {
                const files = Array.from(input.files);
                if (files.length > maxFiles) {
                    return 'You can attach at most ' + maxFiles + ' files.';
                }
                const big = files.find((f) => f.size > maxFile);
                if (big) {
                    return '"' + big.name + '" is ' + human(big.size) + '; the limit per file is ' + human(maxFile) + '.';
                }
                const total = files.reduce((sum, f) => sum + f.size, 0);
                if (total > maxTotal) {
                    return 'The attachments add up to ' + human(total) + '; the combined limit is ' + human(maxTotal) + '.';
                }
                return '';
            }

            function check() {
                const message = problem();
                error.textContent = message;
                error.hidden = message === '';
                return message === '';
            }

            input.addEventListener('change', check);
            form.addEventListener('submit', (event) => {
                if (! check()) {
                    event.preventDefault();
                    input.focus();
                }
            });
        })();
    </script>
@endpush
