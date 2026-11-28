<?php

namespace App\Support;

/**
 * The size, count and type limits for files attached to a bulk message.
 *
 * The configured caps are kept well under the 25 MB message limit most
 * providers (Gmail, Outlook) enforce, because base64 encoding inflates every
 * attachment by a third on the wire. The effective caps also respect PHP's own
 * upload limits, so the compose page never promises more than the server will
 * actually accept.
 */
final class AttachmentLimits
{
    /** Most files one message can carry. */
    public const MAX_FILES = 5;

    /** Largest single file, in kilobytes (Laravel's `max` rule unit). */
    public const MAX_FILE_KB = 10240;

    /** Largest combined size of all files, in kilobytes. */
    public const MAX_TOTAL_KB = 10240;

    /**
     * File types that are accepted. An allowlist rather than a blocklist:
     * executables and scripts are rejected by Gmail and most corporate relays,
     * and one bounced type would fail the entire batch.
     */
    public const EXTENSIONS = [
        'pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'ppt', 'pptx',
        'txt', 'rtf', 'odt', 'ods', 'odp',
        'jpg', 'jpeg', 'png', 'gif', 'webp',
        'zip',
    ];

    /**
     * The largest single file the server will accept, in bytes.
     *
     * @return int the smaller of the app cap and PHP's `upload_max_filesize`
     */
    public static function fileBytes(): int
    {
        return self::smallest(self::MAX_FILE_KB * 1024, ini_get('upload_max_filesize'));
    }

    /**
     * The largest combined upload the server will accept, in bytes.
     *
     * @return int the smaller of the app cap and PHP's `post_max_size`
     */
    public static function totalBytes(): int
    {
        return self::smallest(self::MAX_TOTAL_KB * 1024, ini_get('post_max_size'));
    }

    /**
     * Format a byte count for people, e.g. `2 MB` or `340 KB`.
     *
     * @param  int  $bytes  the size to format
     * @return string the human-readable size
     */
    public static function human(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return rtrim(rtrim(number_format($bytes / 1048576, 1), '0'), '.') . ' MB';
        }

        return max(1, (int) round($bytes / 1024)) . ' KB';
    }

    /**
     * The app cap, lowered to a PHP ini size when that is smaller.
     *
     * @param  int                $cap  the app's own limit in bytes
     * @param  string|false|null  $ini  an ini shorthand size such as `8M`; `0` means unlimited
     * @return int the effective limit in bytes
     */
    private static function smallest(int $cap, string|false|null $ini): int
    {
        $iniBytes = self::iniBytes((string) $ini);

        return $iniBytes > 0 ? min($cap, $iniBytes) : $cap;
    }

    /**
     * Convert an ini shorthand size (`2M`, `512K`, `1G`) to bytes.
     *
     * @param  string  $value  the ini value
     * @return int the size in bytes, 0 when blank or unlimited
     */
    private static function iniBytes(string $value): int
    {
        $value = trim($value);

        if ($value === '') {
            return 0;
        }

        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g'     => $number * 1073741824,
            'm'     => $number * 1048576,
            'k'     => $number * 1024,
            default => $number,
        };
    }
}
