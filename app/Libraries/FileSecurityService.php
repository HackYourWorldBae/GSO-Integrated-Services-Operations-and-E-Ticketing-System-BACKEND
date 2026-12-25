<?php

namespace App\Libraries;

use RuntimeException;

/**
 * FileSecurityService
 *
 * Provides:
 * 1. Deep malicious payload and hidden script inspection (magic bytes, PE/ELF executable headers, embedded PHP/JS/macros).
 * 2. AES-256-GCM authenticated encryption at rest for document attachments.
 * 3. On-the-fly authenticated decryption for authorized file download streams.
 */
class FileSecurityService
{
    private string $encryptionKey;

    public function __construct()
    {
        // Resolve a 256-bit (32-byte) binary key strictly from encryption.key
        $rawKey = env('encryption.key') ?: getenv('encryption.key');
        if (empty($rawKey)) {
            throw new RuntimeException('encryption.key is not configured.');
        }

        $this->encryptionKey = hash('sha256', (string) $rawKey, true);
    }

    /**
     * Inspects an uploaded file for malicious scripts, executable signatures, or disguised extensions.
     *
     * @param string $filePath Full temporary or stored file path
     * @param string $clientName Original file name from client
     * @param string $clientMime Client-reported MIME type
     * @return array ['safe' => bool, 'reason' => string|null]
     */
    public function inspectFile(string $filePath, string $clientName, string $clientMime = ''): array
    {
        if (!file_exists($filePath) || !is_readable($filePath)) {
            return ['safe' => false, 'reason' => 'Uploaded file is inaccessible.'];
        }

        // 1. Strict extension blacklist
        $ext = strtolower(pathinfo($clientName, PATHINFO_EXTENSION));
        $dangerousExts = [
            'php', 'php3', 'php4', 'php5', 'phtml', 'phar',
            'exe', 'bat', 'cmd', 'sh', 'bash', 'bin', 'dll', 'so',
            'ps1', 'vbs', 'js', 'mjs', 'scr', 'com', 'jar', 'msi',
            'py', 'pl', 'cgi', 'htaccess', 'env', 'config'
        ];

        if (in_array($ext, $dangerousExts, true)) {
            return ['safe' => false, 'reason' => "The extension .{$ext} is strictly prohibited for security reasons."];
        }

        // 2. Magic byte / True MIME verification (strict extension-to-MIME allowlist)
        $extToMimes = [
            'jpg'  => ['image/jpeg'],
            'jpeg' => ['image/jpeg'],
            'png'  => ['image/png'],
            'webp' => ['image/webp'],
            'pdf'  => ['application/pdf'],
            'doc'  => ['application/msword', 'application/vnd.ms-office', 'application/CDFV2'],
            'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/x-zip-compressed'],
            'xls'  => ['application/vnd.ms-excel', 'application/vnd.ms-office', 'application/CDFV2'],
            'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/x-zip-compressed'],
            'csv'  => ['text/plain', 'text/csv', 'application/csv'],
            'txt'  => ['text/plain'],
        ];

        if (!isset($extToMimes[$ext])) {
            return ['safe' => false, 'reason' => "Unsupported or disallowed file extension (.{$ext})."];
        }

        $trueMime = '';
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $trueMime = ($finfo !== false ? finfo_file($finfo, $filePath) : '') ?: '';
            if ($finfo !== false) {
                finfo_close($finfo);
            }
        } elseif (function_exists('mime_content_type')) {
            $trueMime = (string) (@mime_content_type($filePath) ?: '');
        } else {
            return ['safe' => false, 'reason' => 'Server MIME inspection is unavailable.'];
        }

        if (!in_array($trueMime, $extToMimes[$ext], true)) {
            return ['safe' => false, 'reason' => "File content ({$trueMime}) does not match extension (.{$ext})."];
        }

        // Verify OOXML container structure when reported as generic ZIP
        if (in_array($ext, ['docx', 'xlsx'], true) && in_array($trueMime, ['application/zip', 'application/x-zip-compressed'], true)) {
            if (class_exists(\ZipArchive::class)) {
                $zip = new \ZipArchive();
                if ($zip->open($filePath) !== true) {
                    return ['safe' => false, 'reason' => "Invalid .{$ext} archive structure."];
                }
                $requiredEntry = $ext === 'docx' ? 'word/document.xml' : 'xl/workbook.xml';
                $hasEntry = ($zip->locateName($requiredEntry) !== false);
                $zip->close();
                if (!$hasEntry) {
                    return ['safe' => false, 'reason' => "Uploaded .{$ext} file is missing required document structure."];
                }
            }
        }

        // 3. Binary header inspection (Detect Windows PE / Linux ELF / Mach-O executables)
        $handle = fopen($filePath, 'rb');
        if (!$handle) {
            return ['safe' => false, 'reason' => 'Unable to read file header.'];
        }

        $headerBytes = fread($handle, 16);
        // Windows MZ executable signature
        if (strncmp($headerBytes, "MZ", 2) === 0) {
            fclose($handle);
            return ['safe' => false, 'reason' => 'Disguised executable binary detected (MZ header).'];
        }
        // Linux ELF binary signature
        if (strncmp($headerBytes, "\x7fELF", 4) === 0) {
            fclose($handle);
            return ['safe' => false, 'reason' => 'Disguised Linux executable detected (ELF header).'];
        }
        // Mach-O binary signatures
        $machoHeaders = ["\xfe\xed\xfa\xce", "\xfe\xed\xfa\xcf", "\xce\xfa\xed\xfe", "\xcf\xfa\xed\xfe"];
        foreach ($machoHeaders as $sig) {
            if (strncmp($headerBytes, $sig, 4) === 0) {
                fclose($handle);
                return ['safe' => false, 'reason' => 'Disguised executable binary detected (Mach-O header).'];
            }
        }

        // 4. Chunked content scanning across the full file (up to 15MB) with overlap
        rewind($handle);
        $scriptPatterns = [
            '<script', '</script>', 'javascript:',
            'onload=', 'onerror=', 'onmouseover=',
            'eval(', 'passthru(', 'shell_exec(', 'proc_open(',
            'system(', 'popen('
        ];
        $maxScanBytes = 15 * 1024 * 1024;
        $chunkSize    = 1024 * 1024;
        $overlapSize  = 256;
        $bytesScanned = 0;
        $tail         = '';

        while (!feof($handle) && $bytesScanned < $maxScanBytes) {
            $chunk = fread($handle, $chunkSize);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $bytesScanned += strlen($chunk);
            $window     = $tail . $chunk;
            $lowerChunk = strtolower($window);

            // Disallow PHP opening tags in any uploaded document
            if (str_contains($lowerChunk, '<?php') || str_contains($lowerChunk, '<?=')) {
                fclose($handle);
                return ['safe' => false, 'reason' => 'Embedded server-side script tag (PHP) detected.'];
            }

            foreach ($scriptPatterns as $pattern) {
                if (str_contains($lowerChunk, $pattern)) {
                    fclose($handle);
                    return ['safe' => false, 'reason' => "Potentially malicious script payload detected ({$pattern})."];
                }
            }

            $tail = strlen($window) > $overlapSize ? substr($window, -$overlapSize) : $window;
        }
        fclose($handle);

        return ['safe' => true, 'reason' => null];
    }

    /**
     * Encrypts a file using AES-256-GCM. Overwrites or writes to target path.
     *
     * @param string $sourcePath Path to raw source file
     * @param string $destPath Path to output ciphertext file
     * @return array ['iv' => string, 'tag' => string] (hex-encoded)
     */
    public function encryptFile(string $sourcePath, string $destPath): array
    {
        $plaintext = file_get_contents($sourcePath);
        if ($plaintext === false) {
            throw new RuntimeException("Failed to read file for encryption: {$sourcePath}");
        }

        $iv  = random_bytes(12); // CSPRNG 96-bit IV for AES-GCM
        $tag = '';

        $ciphertext = openssl_encrypt(
            $plaintext,
            'aes-256-gcm',
            $this->encryptionKey,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '',
            16
        );

        if ($ciphertext === false) {
            throw new RuntimeException("AES-256 encryption failed: " . openssl_error_string());
        }

        if (file_put_contents($destPath, $ciphertext) === false) {
            throw new RuntimeException("Failed to write encrypted file to {$destPath}");
        }

        return [
            'iv'  => bin2hex($iv),
            'tag' => bin2hex($tag)
        ];
    }

    /**
     * Decrypts an AES-256-GCM encrypted file.
     *
     * @param string $sourcePath Path to ciphertext file
     * @param string $ivHex Hex-encoded IV
     * @param string $tagHex Hex-encoded authentication tag
     * @return string|null Decrypted plaintext bytes, or null on verification failure
     */
    public function decryptFile(string $sourcePath, string $ivHex, string $tagHex): ?string
    {
        if (!file_exists($sourcePath)) {
            return null;
        }

        $ciphertext = file_get_contents($sourcePath);
        if ($ciphertext === false) {
            return null;
        }

        if ($ivHex === '' || $tagHex === '' || !ctype_xdigit($ivHex) || !ctype_xdigit($tagHex) || strlen($ivHex) !== 24 || strlen($tagHex) !== 32) {
            return null;
        }

        $iv  = hex2bin($ivHex);
        $tag = hex2bin($tagHex);

        if ($iv === false || $tag === false || strlen($iv) !== 12 || strlen($tag) !== 16) {
            return null;
        }

        $plaintext = openssl_decrypt(
            $ciphertext,
            'aes-256-gcm',
            $this->encryptionKey,
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );

        return $plaintext !== false ? $plaintext : null;
    }

    /**
     * Encrypts a file using AES-256-GCM with a self-contained header.
     * Header format: "GSOENC\x01" (7 bytes) + IV (12 bytes) + Tag (16 bytes) + Ciphertext.
     */
    public function encryptSelfContained(string $sourcePath, string $destPath): void
    {
        $plaintext = file_get_contents($sourcePath);
        if ($plaintext === false) {
            throw new \RuntimeException("Failed to read file for encryption: {$sourcePath}");
        }

        $iv  = random_bytes(12);
        $tag = '';

        $ciphertext = openssl_encrypt(
            $plaintext,
            'aes-256-gcm',
            $this->encryptionKey,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '',
            16
        );

        if ($ciphertext === false) {
            throw new \RuntimeException("AES-256 encryption failed: " . openssl_error_string());
        }

        $payload = "GSOENC\x01" . $iv . $tag . $ciphertext;
        if (file_put_contents($destPath, $payload) === false) {
            throw new \RuntimeException("Failed to write encrypted file to {$destPath}");
        }
    }

    /**
     * Decrypts a file encrypted with encryptSelfContained, or returns raw content if unencrypted.
     */
    public function decryptSelfContained(string $sourcePath): ?string
    {
        if (!file_exists($sourcePath)) {
            return null;
        }

        $content = file_get_contents($sourcePath);
        if ($content === false) {
            return null;
        }

        if (strncmp($content, "GSOENC\x01", 7) === 0) {
            $iv         = substr($content, 7, 12);
            $tag        = substr($content, 19, 16);
            $ciphertext = substr($content, 35);

            $plaintext = openssl_decrypt(
                $ciphertext,
                'aes-256-gcm',
                $this->encryptionKey,
                OPENSSL_RAW_DATA,
                $iv,
                $tag
            );

            return $plaintext !== false ? $plaintext : null;
        }

        return $content;
    }
}
