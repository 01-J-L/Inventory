<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Validates and stores an uploaded file safely. Used by expense receipts
 * (Phase 10) and Excel imports (Phase 13).
 *
 *   $stored = UploadValidator::profile('document')->store($request->file('receipt'), 'expenses');
 *
 * Protections
 *  - the type is decided by the file's CONTENT (finfo MIME sniffing), not by
 *    its name or the browser's claim, and must match an allowed extension;
 *  - executable names are refused outright (.php, .phtml, .phar, double
 *    extensions such as invoice.php.jpg, .htaccess ...);
 *  - images must decode as real images; SVG is not accepted (it can carry script);
 *  - size limits per profile; PHP's own upload errors are reported;
 *  - stored under storage/private_uploads (outside public/) with a random name,
 *    never the user's file name; served later only through an authorised route.
 */
final class UploadValidator
{
    /** @var array<string, array{max_bytes: int, types: array<string, list<string>>}> */
    private const PROFILES = [
        // Receipts and supporting documents
        'document' => [
            'max_bytes' => 5 * 1024 * 1024,
            'types' => [
                'pdf' => ['application/pdf'],
                'jpg' => ['image/jpeg'],
                'jpeg' => ['image/jpeg'],
                'png' => ['image/png'],
                'webp' => ['image/webp'],
            ],
        ],
        // Excel imports
        'spreadsheet' => [
            'max_bytes' => 10 * 1024 * 1024,
            'types' => [
                'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
                'csv' => ['text/csv', 'text/plain', 'application/csv'],
            ],
        ],
    ];

    private const BLOCKED_EXTENSIONS = [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'pht', 'phps', 'cgi', 'pl', 'py',
        'sh', 'bat', 'cmd', 'exe', 'com', 'js', 'jsp', 'asp', 'aspx', 'htaccess', 'htm', 'html', 'svg', 'shtml',
    ];

    /** @param array{max_bytes: int, types: array<string, list<string>>} $profile */
    private function __construct(private array $profile)
    {
    }

    public static function profile(string $name): self
    {
        $profile = self::PROFILES[$name] ?? throw new RuntimeException("Unknown upload profile: {$name}");
        return new self($profile);
    }

    /**
     * Checks a $_FILES entry. Returns a user-facing error, or null if valid.
     *
     * @param array<string, mixed>|null $file
     */
    public function validate(?array $file): ?string
    {
        if ($file === null || !isset($file['error'], $file['tmp_name'], $file['name'], $file['size'])) {
            return 'No file was uploaded.';
        }
        if (is_array($file['error'])) {
            return 'Upload one file at a time.';
        }

        $error = (int) $file['error'];
        if ($error !== UPLOAD_ERR_OK) {
            return match ($error) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The file is larger than the server allows.',
                UPLOAD_ERR_PARTIAL => 'The file was only partly uploaded. Please try again.',
                UPLOAD_ERR_NO_FILE => 'No file was uploaded.',
                default => 'The file could not be uploaded (server error ' . $error . ').',
            };
        }

        $tmp = (string) $file['tmp_name'];
        if (!is_file($tmp) || (PHP_SAPI !== 'cli' && !is_uploaded_file($tmp))) {
            return 'The upload is not valid.';
        }

        $size = (int) filesize($tmp);
        if ($size <= 0) {
            return 'The file is empty.';
        }
        if ($size > $this->profile['max_bytes']) {
            return 'The file is too large (maximum ' . round($this->profile['max_bytes'] / 1048576) . ' MB).';
        }

        $name = (string) $file['name'];
        if ($name === '' || str_contains($name, "\0") || mb_strlen($name) > 190) {
            return 'The file name is not valid.';
        }
        $parts = array_map('strtolower', explode('.', basename(str_replace('\\', '/', $name))));
        if (count($parts) < 2) {
            return 'The file has no extension.';
        }
        foreach (array_slice($parts, 1) as $part) {
            if (in_array($part, self::BLOCKED_EXTENSIONS, true)) {
                return 'This type of file is not allowed.';
            }
        }
        $ext = (string) end($parts);
        if (!isset($this->profile['types'][$ext])) {
            return 'Allowed file types: ' . strtoupper(implode(', ', array_keys($this->profile['types']))) . '.';
        }

        $content = @file_get_contents($tmp);
        if ($content === false) {
            return 'The file content does not match its .' . $ext . ' extension.';
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($content);
        if (!in_array($mime, $this->profile['types'][$ext], true)) {
            return 'The file content does not match its .' . $ext . ' extension.';
        }

        if (str_starts_with($mime, 'image/') && @getimagesize($tmp) === false) {
            return 'The image file is damaged or not a real image.';
        }

        $head = substr($content, 0, 4096);
        if (preg_match('/<\?php|<\?=|<script\b/i', $head) && $mime !== 'application/pdf') {
            return 'The file contains code and was refused.';
        }

        return null;
    }

    /**
     * Validates, then moves the file to storage/private_uploads/<folder>/YYYY/MM/
     * under a random name.
     *
     * @param array<string, mixed>|null $file
     * @return array{path: string, original_name: string, mime: string, size: int, sha256: string}
     *         path is relative to storage/private_uploads
     */
    public function store(?array $file, string $folder): array
    {
        $error = $this->validate($file);
        if ($error !== null) {
            throw new RuntimeException($error);
        }
        if (!preg_match('/^[a-z0-9_-]+$/', $folder)) {
            throw new RuntimeException('Invalid upload folder.');
        }

        $tmp = (string) $file['tmp_name'];
        $ext = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        $relDir = $folder . '/' . gmdate('Y/m');
        $absDir = storage_path('private_uploads/' . $relDir);
        if (!is_dir($absDir) && !mkdir($absDir, 0770, true) && !is_dir($absDir)) {
            throw new RuntimeException('Upload folder could not be created.');
        }

        $stored = bin2hex(random_bytes(16)) . '.' . $ext;
        $target = $absDir . '/' . $stored;
        $moved = PHP_SAPI === 'cli' ? rename($tmp, $target) : move_uploaded_file($tmp, $target);
        if (!$moved) {
            throw new RuntimeException('The file could not be saved.');
        }
        @chmod($target, 0640);

        return [
            'path' => $relDir . '/' . $stored,
            'original_name' => mb_substr(basename(str_replace('\\', '/', (string) $file['name'])), 0, 190),
            'mime' => (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer((string) @file_get_contents($target)),
            'size' => (int) filesize($target),
            'sha256' => (string) hash_file('sha256', $target),
        ];
    }
}
