<?php

namespace App\Http\Requests;

use App\Support\AttachmentLimits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Validator;

/**
 * Validates the composed message, and any attachments, on the send step.
 */
class SendBatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'subject'       => ['required', 'string', 'max:255'],
            'body'          => ['required', 'string'],
            'attachments'   => ['nullable', 'array', 'max:' . AttachmentLimits::MAX_FILES],
            'attachments.*' => [
                'file',
                'extensions:' . implode(',', AttachmentLimits::EXTENSIONS),
                'max:' . AttachmentLimits::MAX_FILE_KB,
            ],
        ];
    }

    /**
     * Name each attachment by its file name in error messages, not `attachments.0`.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        $names = [];

        foreach ((array) $this->file('attachments', []) as $i => $file) {
            if ($file instanceof UploadedFile) {
                $names["attachments.{$i}"] = '"' . $file->getClientOriginalName() . '"';
            }
        }

        return $names;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $types = implode(', ', AttachmentLimits::EXTENSIONS);

        return [
            'attachments.max'          => 'You can attach at most :max files.',
            'attachments.*.extensions' => "The attachment :attribute is not an allowed type. Allowed: {$types}.",
            'attachments.*.max'        => 'The attachment :attribute is larger than '
                . AttachmentLimits::human(AttachmentLimits::MAX_FILE_KB * 1024) . '.',
            // Raised when PHP refused the file before Laravel saw it — almost
            // always upload_max_filesize being smaller than the file.
            'attachments.*.uploaded'   => 'The attachment :attribute could not be uploaded. '
                . 'The server accepts files up to ' . AttachmentLimits::human(AttachmentLimits::fileBytes()) . '.',
        ];
    }

    /**
     * Enforce the combined size, which no per-file rule can see.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                $total = 0;

                foreach ((array) $this->file('attachments', []) as $file) {
                    if ($file instanceof UploadedFile && $file->isValid()) {
                        $total += (int) $file->getSize();
                    }
                }

                if ($total > AttachmentLimits::MAX_TOTAL_KB * 1024) {
                    $validator->errors()->add(
                        'attachments',
                        'The attachments add up to ' . AttachmentLimits::human($total)
                            . '; the combined limit is '
                            . AttachmentLimits::human(AttachmentLimits::MAX_TOTAL_KB * 1024) . '.',
                    );
                }
            },
        ];
    }
}
