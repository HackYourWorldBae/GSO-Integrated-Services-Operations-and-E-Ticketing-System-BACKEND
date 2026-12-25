<?php

namespace App\Libraries;

use App\Models\SystemBackupModel;
use App\Models\AccountActivityLogModel;
use App\Models\TicketLogModel;
use App\Models\SystemSettingModel;
use Config\Database;
use Ifsnop\Mysqldump\Mysqldump;
use mysqli;
use Throwable;

/**
 * BackupService
 *
 * Coordinates MySQL database dumps, Google Drive synchronization,
 * integrity verification, and safe database restoration.
 */
class BackupService
{
    private SystemBackupModel $backupModel;
    private GoogleDriveService $driveService;
    private AccountActivityLogModel $activityLogModel;
    private TicketLogModel $ticketLogModel;
    private SystemSettingModel $settingModel;
    private string $backupDir;

    public function __construct(
        ?SystemBackupModel $backupModel = null,
        ?GoogleDriveService $driveService = null,
        ?AccountActivityLogModel $activityLogModel = null,
        ?TicketLogModel $ticketLogModel = null,
        ?SystemSettingModel $settingModel = null
    ) {
        $this->backupModel      = $backupModel ?? new SystemBackupModel();
        $this->driveService     = $driveService ?? new GoogleDriveService();
        $this->activityLogModel = $activityLogModel ?? new AccountActivityLogModel();
        $this->ticketLogModel   = $ticketLogModel ?? new TicketLogModel();
        $this->settingModel     = $settingModel ?? new SystemSettingModel();
        $this->backupDir        = WRITEPATH . 'backups' . DIRECTORY_SEPARATOR;

        if (!is_dir($this->backupDir)) {
            mkdir($this->backupDir, 0755, true);
        }
    }

    /**
     * Create a full unified snapshot (database + media) and sync to Google Drive.
     * All backups are unified full snapshots to eliminate restore conflicts.
     *
     * @param ?string $userId Superadmin user ID performing the backup
     * @param string $type 'manual' or 'scheduled'
     * @param string $notes Optional descriptive note
     * @param string $category 'full' (unified snapshot)
     * @return array Result summary with backup record
     */
    public function createBackup(?string $userId = null, string $type = 'manual', string $notes = '', string $category = 'full'): array
    {
        // Unified full snapshot bundling MySQL database dump + all uploaded media files
        return $this->createFullBackup($userId, $type, $notes);
    }

    /**
     * Restore database and media files from an existing backup record.
     * Supports explicitly choosing storage source:
     *   - 'local': Restores from the server's onsite storage disk.
     *   - 'google_drive': Force-downloads fresh copy from Google Drive cloud storage.
     *   - 'auto': Restores from local if present, else downloads from Google Drive.
     */
    public function restoreBackup(int $backupId, ?string $userId = null, string $source = 'auto'): array
    {
        $backup = $this->backupModel->find($backupId);
        if (!$backup) {
            return [
                'success' => false,
                'message' => 'Backup record not found.',
            ];
        }

        $filePath    = $backup['file_path'];
        $sourceLabel = 'Local Onsite Storage';

        if ($source === 'google_drive') {
            if (!empty($backup['google_drive_file_id']) && $this->driveService->isConfigured()) {
                $downloadResult = $this->driveService->downloadFile(
                    $backup['google_drive_file_id'],
                    $filePath
                );

                if (!$downloadResult['success']) {
                    return [
                        'success' => false,
                        'message' => 'Google Drive cloud download failed: ' . $downloadResult['error'],
                    ];
                }
                $sourceLabel = 'Google Drive Cloud';
            } else {
                return [
                    'success' => false,
                    'message' => 'Google Drive cloud backup is not available for this snapshot entry.',
                ];
            }
        } elseif ($source === 'local') {
            if (!file_exists($filePath)) {
                return [
                    'success' => false,
                    'message' => 'Local onsite backup file not found on disk: ' . basename($filePath),
                ];
            }
            $sourceLabel = 'Local Onsite Storage';
        } else {
            // Auto mode: always prefer the latest between Local onsite file and Google Drive cloud file
            $localExists = file_exists($filePath);
            $driveExists = !empty($backup['google_drive_file_id']) && $this->driveService->isConfigured();

            if ($localExists && $driveExists) {
                $localMtime = (int) filemtime($filePath);
                $driveMeta  = $this->driveService->getFileMetadata($backup['google_drive_file_id']);
                $driveMtime = !empty($driveMeta['modified_time']) ? (int) strtotime($driveMeta['modified_time']) : 0;

                // If Google Drive has a newer file version, pull it; otherwise use the local copy
                if ($driveMtime > $localMtime) {
                    $downloadResult = $this->driveService->downloadFile(
                        $backup['google_drive_file_id'],
                        $filePath
                    );
                    if ($downloadResult['success']) {
                        $sourceLabel = 'Google Drive Cloud (Newer Version Detected)';
                    } else {
                        $sourceLabel = 'Local Onsite Storage (Drive download fallback)';
                    }
                } else {
                    $sourceLabel = 'Local Onsite Storage (Latest Version)';
                }
            } elseif ($localExists) {
                $sourceLabel = 'Local Onsite Storage';
            } elseif ($driveExists) {
                $downloadResult = $this->driveService->downloadFile(
                    $backup['google_drive_file_id'],
                    $filePath
                );

                if (!$downloadResult['success']) {
                    return [
                        'success' => false,
                        'message' => 'Local backup missing and Google Drive download failed: ' . $downloadResult['error'],
                    ];
                }
                $sourceLabel = 'Google Drive Cloud (Auto-downloaded)';
            } else {
                return [
                    'success' => false,
                    'message' => 'Backup file not found locally or on Google Drive.',
                ];
            }
        }

        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        if ($ext !== 'gsobak') {
            return [
                'success' => false,
                'message' => 'Only signed, encrypted GSO system backup archives (.gsobak) are accepted for restoration.',
            ];
        }

        $tempZipPath = $this->backupDir . 'restore_decrypted_' . bin2hex(random_bytes(8)) . '.zip';
        try {
            $verify = $this->verifyAndDecryptBackup($filePath, $tempZipPath);
            if (!$verify['success']) {
                return $verify;
            }
            return $this->executeZipRestore($tempZipPath, "{$backup['file_name']} [{$sourceLabel}]", $userId);
        } finally {
            if (file_exists($tempZipPath)) {
                @unlink($tempZipPath);
            }
        }
    }

    /**
     * Derive separate encryption and HMAC keys for backup archives from encryption.key.
     *
     * @return array{encKey: string, macKey: string}
     */
    private function getBackupKeys(): array
    {
        $rawKey = env('encryption.key') ?: getenv('encryption.key');
        if (empty($rawKey)) {
            throw new \RuntimeException('encryption.key is not configured.');
        }

        return [
            'encKey' => hash_hmac('sha256', 'gso-backup-enc', (string) $rawKey, true),
            'macKey' => hash_hmac('sha256', 'gso-backup-mac', (string) $rawKey, true),
        ];
    }

    /**
     * Encrypt and HMAC-SHA256 sign a ZIP archive into a .gsobak file (Encrypt-then-MAC).
     * Format: "GSOBK1\x01" (7) + IV (12) + Tag (16) + Ciphertext + HMAC-SHA256 (32).
     */
    private function encryptAndSignBackup(string $sourceZipPath, string $destPath): void
    {
        $plaintext = file_get_contents($sourceZipPath);
        if ($plaintext === false) {
            throw new \RuntimeException('Failed to read staging ZIP archive for encryption.');
        }

        $keys = $this->getBackupKeys();
        $iv   = random_bytes(12);
        $tag  = '';

        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $keys['encKey'], OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($ciphertext === false) {
            throw new \RuntimeException('Backup encryption failed.');
        }

        $body = "GSOBK1\x01" . $iv . $tag . $ciphertext;
        $mac  = hash_hmac('sha256', $body, $keys['macKey'], true);

        if (file_put_contents($destPath, $body . $mac) === false) {
            throw new \RuntimeException('Failed to write encrypted backup archive.');
        }
    }

    /**
     * Verify HMAC-SHA256 signature and decrypt a .gsobak archive to a temporary ZIP path.
     */
    private function verifyAndDecryptBackup(string $sourcePath, string $destZipPath): array
    {
        if (!file_exists($sourcePath)) {
            return ['success' => false, 'message' => 'Backup archive file does not exist.'];
        }

        $payload = file_get_contents($sourcePath);
        if ($payload === false || strlen($payload) < (7 + 12 + 16 + 32)) {
            return ['success' => false, 'message' => 'Backup archive is invalid or truncated.'];
        }

        $magic = substr($payload, 0, 7);
        if ($magic !== "GSOBK1\x01") {
            return ['success' => false, 'message' => 'Unrecognized backup format. Only signed GSO (.gsobak) backups are accepted.'];
        }

        $body        = substr($payload, 0, -32);
        $providedMac = substr($payload, -32);

        $keys        = $this->getBackupKeys();
        $expectedMac = hash_hmac('sha256', $body, $keys['macKey'], true);
        if (!hash_equals($expectedMac, $providedMac)) {
            return ['success' => false, 'message' => 'Backup integrity verification failed: invalid signature or tampered archive.'];
        }

        $iv         = substr($body, 7, 12);
        $tag        = substr($body, 19, 16);
        $ciphertext = substr($body, 35);

        $plaintext = openssl_decrypt($ciphertext, 'aes-256-gcm', $keys['encKey'], OPENSSL_RAW_DATA, $iv, $tag);
        if ($plaintext === false) {
            return ['success' => false, 'message' => 'Backup decryption failed: authentication tag mismatch.'];
        }

        if (file_put_contents($destZipPath, $plaintext) === false) {
            return ['success' => false, 'message' => 'Failed to stage decrypted backup archive.'];
        }

        return ['success' => true, 'message' => 'Verified and decrypted.'];
    }

    /**
     * Automatically restore the latest snapshot available in the repository.
     */
    public function restoreLatestSnapshot(?string $userId = null, string $source = 'auto'): array
    {
        $latest = $this->backupModel->getLatestBackup();
        if (!$latest) {
            return [
                'success' => false,
                'message' => 'No snapshot records found in the repository.',
            ];
        }

        return $this->restoreBackup((int) $latest['id'], $userId, $source);
    }

    /**
     * Restore database and media files from an uploaded signed, encrypted .gsobak backup.
     * Unsigned/external .sql or .zip uploads are rejected.
     */
    public function restoreFromUpload(string $uploadedTempPath, string $originalName, ?string $userId = null): array
    {
        if (!file_exists($uploadedTempPath) || filesize($uploadedTempPath) === 0) {
            return [
                'success' => false,
                'message' => 'Uploaded file is invalid or empty.',
            ];
        }

        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if ($ext !== 'gsobak') {
            return [
                'success' => false,
                'message' => 'Only signed, encrypted GSO system backup archives (.gsobak) are accepted for restoration.',
            ];
        }

        $safeBase    = preg_replace('/[^a-zA-Z0-9._-]/', '_', basename($originalName));
        $destPath    = $this->backupDir . 'restore_upload_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '_' . $safeBase;
        $tempZipPath = $this->backupDir . 'restore_decrypted_' . bin2hex(random_bytes(8)) . '.zip';

        if (!move_uploaded_file($uploadedTempPath, $destPath) && !copy($uploadedTempPath, $destPath)) {
            return [
                'success' => false,
                'message' => 'Failed to store uploaded backup file.',
            ];
        }

        try {
            $verify = $this->verifyAndDecryptBackup($destPath, $tempZipPath);
            if (!$verify['success']) {
                return $verify;
            }
            return $this->executeZipRestore($tempZipPath, $safeBase, $userId);
        } finally {
            if (file_exists($destPath)) {
                @unlink($destPath);
            }
            if (file_exists($tempZipPath)) {
                @unlink($tempZipPath);
            }
        }
    }

    /**
     * Re-sync a local backup to Google Drive.
     */
    public function syncToGoogleDrive(int $backupId): array
    {
        $backup = $this->backupModel->find($backupId);
        if (!$backup) {
            return [
                'success' => false,
                'message' => 'Backup record not found.',
            ];
        }

        if (!file_exists($backup['file_path'])) {
            return [
                'success' => false,
                'message' => 'Local backup file does not exist on disk.',
            ];
        }

        if (!$this->driveService->isConfigured()) {
            return [
                'success' => false,
                'message' => $this->driveService->getInitError() ?? 'Google Drive is not configured.',
            ];
        }

        $upload = $this->driveService->uploadFile($backup['file_path'], $backup['file_name']);

        if ($upload['success']) {
            $this->backupModel->update($backupId, [
                'google_drive_file_id' => $upload['file_id'],
                'google_drive_link'    => $upload['web_link'],
                'google_drive_status'  => 'uploaded',
                'google_drive_error'   => null,
            ]);

            try {
                $this->activityLogModel->logEvent([
                    'actor_id'       => null,
                    'event_type'     => 'SYSTEM_BACKUP_SYNCED',
                    'severity'       => 'info',
                    'device_summary' => 'Cloud Synchronization',
                    'details'        => "Backup snapshot {$backup['file_name']} synced to Google Drive.",
                    'metadata'       => ['file_name' => $backup['file_name'], 'file_id' => $upload['file_id']],
                ]);
            } catch (Throwable $ignored) {}

            return [
                'success'   => true,
                'message'   => 'Successfully synced backup to Google Drive.',
                'file_id'   => $upload['file_id'],
                'web_link'  => $upload['web_link'],
            ];
        }

        $this->backupModel->update($backupId, [
            'google_drive_status' => 'failed',
            'google_drive_error'  => $upload['error'],
        ]);

        return [
            'success' => false,
            'message' => 'Google Drive upload failed: ' . $upload['error'],
        ];
    }

    /**
     * Delete a backup locally and from Google Drive.
     */
    public function deleteBackup(int $backupId, ?string $userId = null): array
    {
        $backup = $this->backupModel->find($backupId);
        if (!$backup) {
            return [
                'success' => false,
                'message' => 'Backup not found.',
            ];
        }

        // Delete from Google Drive if present
        if (!empty($backup['google_drive_file_id']) && $this->driveService->isConfigured()) {
            $this->driveService->deleteFile($backup['google_drive_file_id']);
        }

        // Delete local file
        if (file_exists($backup['file_path'])) {
            @unlink($backup['file_path']);
        }

        // Delete database record
        $this->backupModel->delete($backupId);

        // Audit log
        try {
            $this->activityLogModel->logEvent([
                'actor_id'       => $userId,
                'event_type'     => 'SYSTEM_BACKUP_DELETED',
                'severity'       => 'notice',
                'device_summary' => 'System Backup',
                'details'        => "Backup snapshot deleted: {$backup['file_name']}",
                'metadata'       => ['file_name' => $backup['file_name']],
            ]);
            // Non-blocking audit log only (ticket_logs requires a valid ticket FK)
        } catch (Throwable $logErr) {
            // Non-blocking log failure
        }

        return [
            'success' => true,
            'message' => 'Backup deleted successfully.',
        ];
    }

    /**
     * Execute SQL restore script via native MySQLi connection.
     */
    private function executeSqlRestore(string $sqlFilePath, string $sourceName, ?string $userId = null): array
    {
        $db = Database::connect();
        $dbHost = $db->hostname;
        $dbUser = $db->username;
        $dbPass = $db->password;
        $dbName = $db->database;
        $dbPort = $db->port ?: 3306;

        $mysqli = new mysqli($dbHost, $dbUser, $dbPass, $dbName, (int)$dbPort);

        if ($mysqli->connect_error) {
            return [
                'success' => false,
                'message' => 'Database connection failed: ' . $mysqli->connect_error,
            ];
        }

        $mysqli->set_charset("utf8mb4");

        // Increase execution time limit for restoration of large dumps
        @set_time_limit(300);

        try {
            $mysqli->query("SET FOREIGN_KEY_CHECKS = 0;");

            $sqlContent = file_get_contents($sqlFilePath);
            if ($sqlContent === false || strlen(trim($sqlContent)) === 0) {
                throw new \RuntimeException('SQL backup content could not be read or is empty.');
            }

            if ($mysqli->multi_query($sqlContent)) {
                do {
                    // Flush multi-query results
                    if ($result = $mysqli->store_result()) {
                        $result->free();
                    }
                } while ($mysqli->more_results() && $mysqli->next_result());
            }

            if ($mysqli->error) {
                throw new \RuntimeException('MySQL Error during execution: ' . $mysqli->error);
            }

            $mysqli->query("SET FOREIGN_KEY_CHECKS = 1;");
            $mysqli->close();

            // Audit log
            try {
                $this->activityLogModel->logEvent([
                    'actor_id'       => $userId,
                    'event_type'     => 'SYSTEM_RESTORE_EXECUTED',
                    'severity'       => 'warning',
                    'device_summary' => 'Disaster Recovery (SQL)',
                    'details'        => "Database restored from snapshot: {$sourceName}",
                    'metadata'       => ['restored_from' => $sourceName],
                ]);
            } catch (Throwable $logErr) {
                // Non-blocking log failure
            }

            return [
                'success' => true,
                'message' => "Database restored successfully from {$sourceName}.",
            ];
        } catch (Throwable $e) {
            if (isset($mysqli) && $mysqli->ping()) {
                $mysqli->query("SET FOREIGN_KEY_CHECKS = 1;");
                $mysqli->close();
            }

            log_message('error', 'Database restore error: ' . $e->getMessage());

            return [
                'success' => false,
                'message' => 'Database restoration failed: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Create a ZIP archive of all uploaded files, images, and documents in writable/uploads.
     */
    public function createMediaBackup(?string $userId = null, string $type = 'manual', string $notes = ''): array
    {
        @set_time_limit(300);
        $timestamp = date('Ymd_His');
        $fileName  = "media_backup_{$timestamp}.zip";
        $filePath  = $this->backupDir . $fileName;
        $uploadsDir = WRITEPATH . 'uploads' . DIRECTORY_SEPARATOR;

        if (!is_dir($uploadsDir)) {
            mkdir($uploadsDir, 0755, true);
        }

        try {
            $zip = new \ZipArchive();
            if ($zip->open($filePath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('Failed to initialize ZIP archive for media backup.');
            }

            $fileCount = $this->addDirectoryToZip($zip, $uploadsDir, 'uploads');
            $zip->close();

            if (!file_exists($filePath) || filesize($filePath) === 0) {
                throw new \RuntimeException('Media archive generated an empty file.');
            }

            $fileSizeBytes = (int) filesize($filePath);

            $backupRecordId = $this->backupModel->insert([
                'file_name'           => $fileName,
                'file_path'           => $filePath,
                'file_size_bytes'     => $fileSizeBytes,
                'backup_type'         => $type,
                'backup_category'     => 'media',
                'tables_included'     => json_encode(['media_files_count' => $fileCount]),
                'google_drive_status' => 'pending',
                'status'              => 'completed',
                'notes'               => $notes ?: "Media & uploads archive ({$fileCount} files)",
                'created_by'          => $userId,
            ]);

            // Sync to Google Drive under 'Media' subfolder
            $driveStatus = 'not_configured';
            $driveFileId = null;
            $driveLink   = null;
            $driveError  = null;

            if ($this->driveService->isConfigured()) {
                $uploadResult = $this->driveService->uploadFile($filePath, $fileName, 'media');
                if ($uploadResult['success']) {
                    $driveStatus = 'uploaded';
                    $driveFileId = $uploadResult['file_id'];
                    $driveLink   = $uploadResult['web_link'];
                } else {
                    $driveStatus = 'failed';
                    $driveError  = $uploadResult['error'];
                }
            } else {
                $driveError = $this->driveService->getInitError() ?? 'Google Drive credentials not configured.';
            }

            $this->backupModel->update($backupRecordId, [
                'google_drive_file_id' => $driveFileId,
                'google_drive_link'    => $driveLink,
                'google_drive_status'  => $driveStatus,
                'google_drive_error'   => $driveError,
            ]);

            try {
                $this->activityLogModel->logEvent([
                    'actor_id'       => $userId,
                    'event_type'     => 'SYSTEM_BACKUP_CREATED',
                    'severity'       => 'info',
                    'device_summary' => 'Media Archive',
                    'details'        => "Media & documents backup created: {$fileName} ({$fileCount} files, " . number_format($fileSizeBytes) . " bytes)",
                    'metadata'       => [
                        'file_name'         => $fileName,
                        'category'          => 'media',
                        'files_count'       => $fileCount,
                        'size_bytes'        => $fileSizeBytes,
                        'cloud_sync_status' => $driveStatus,
                    ],
                ]);
            } catch (Throwable $ignored) {}

            $finalRecord = $this->backupModel->find($backupRecordId);

            // Enforce rolling retention limit (max 5 snapshots)
            $retentionResult = $this->enforceRetentionLimit(5, $userId);

            return [
                'success'   => true,
                'message'   => "Media backup created successfully ({$fileCount} files archived).",
                'backup'    => $finalRecord,
                'retention' => $retentionResult,
            ];
        } catch (Throwable $e) {
            if (file_exists($filePath)) {
                @unlink($filePath);
            }
            log_message('error', '[BackupService::createMediaBackup] ' . $e->getMessage());
            return [
                'success' => false,
                'message' => 'Media backup failed: ' . $e->getMessage(),
                'backup'  => null,
            ];
        }
    }

    /**
     * Create a Full System Archive bundling MySQL database dump + all uploaded media files into a single ZIP.
     */
    public function createFullBackup(?string $userId = null, string $type = 'manual', string $notes = ''): array
    {
        @set_time_limit(300);
        $db     = Database::connect();
        $dbName = $db->database;
        $dbHost = $db->hostname;
        $dbUser = $db->username;
        $dbPass = $db->password;
        $dbPort = $db->port ?: 3306;

        $timestamp = date('Ymd_His');
        $fileName  = "snapshot_{$timestamp}.gsobak";
        $filePath  = $this->backupDir . $fileName;
        $tempZip   = $this->backupDir . "temp_snapshot_{$timestamp}_" . bin2hex(random_bytes(4)) . ".zip";
        $tempSql   = $this->backupDir . "temp_dump_{$timestamp}.sql";
        $uploadsDir = WRITEPATH . 'uploads' . DIRECTORY_SEPARATOR;

        try {
            // 1. Generate SQL dump (excluding ephemeral token/session/OTP tables)
            $dumpSettings = [
                'add-drop-table'             => true,
                'add-locks'                  => false,
                'extended-insert'            => true,
                'disable-foreign-keys-check' => true,
                'single-transaction'         => true,
                'lock-tables'                => false,
                'default-character-set'      => 'utf8mb4',
                'exclude-tables'             => ['system_backups', 'password_resets', 'user_mfa_challenges', 'user_sessions'],
            ];

            $dsn  = "mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4";
            $dump = new Mysqldump($dsn, $dbUser, $dbPass, $dumpSettings);
            $dump->start($tempSql);

            // 2. Create staging ZIP archive
            $zip = new \ZipArchive();
            if ($zip->open($tempZip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('Failed to initialize Full System ZIP archive.');
            }

            if (file_exists($tempSql)) {
                $zip->addFile($tempSql, 'database.sql');
            }

            $mediaCount = 0;
            if (is_dir($uploadsDir)) {
                $mediaCount = $this->addDirectoryToZip($zip, $uploadsDir, 'uploads');
            }

            $tables = $db->listTables();
            $manifest = [
                'system'            => 'GSO Integrated Services Operations & E-Ticketing System',
                'archive_type'      => 'full_disaster_recovery',
                'format'            => 'GSOBK1',
                'database'          => $dbName,
                'tables_count'      => count($tables),
                'media_files_count' => $mediaCount,
                'created_at'        => date('Y-m-d H:i:s'),
                'created_by'        => $userId,
            ];
            $zip->addFromString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $zip->close();

            // 3. Encrypt & HMAC-SHA256 sign staging ZIP into final .gsobak archive
            $this->encryptAndSignBackup($tempZip, $filePath);

            if (file_exists($tempSql)) {
                @unlink($tempSql);
            }
            if (file_exists($tempZip)) {
                @unlink($tempZip);
            }

            $fileSizeBytes = (int) filesize($filePath);

            $backupRecordId = $this->backupModel->insert([
                'file_name'           => $fileName,
                'file_path'           => $filePath,
                'file_size_bytes'     => $fileSizeBytes,
                'backup_type'         => $type,
                'backup_category'     => 'full',
                'tables_included'     => json_encode($tables),
                'google_drive_status' => 'pending',
                'status'              => 'completed',
                'notes'               => $notes ?: "Full system snapshot: Database + {$mediaCount} uploads",
                'created_by'          => $userId,
            ]);

            // Sync to Google Drive under 'Databases' subfolder
            $driveStatus = 'not_configured';
            $driveFileId = null;
            $driveLink   = null;
            $driveError  = null;

            if ($this->driveService->isConfigured()) {
                $uploadResult = $this->driveService->uploadFile($filePath, $fileName, 'full');
                if ($uploadResult['success']) {
                    $driveStatus = 'uploaded';
                    $driveFileId = $uploadResult['file_id'];
                    $driveLink   = $uploadResult['web_link'];
                } else {
                    $driveStatus = 'failed';
                    $driveError  = $uploadResult['error'];
                }
            } else {
                $driveError = $this->driveService->getInitError() ?? 'Google Drive credentials not configured.';
            }

            $this->backupModel->update($backupRecordId, [
                'google_drive_file_id' => $driveFileId,
                'google_drive_link'    => $driveLink,
                'google_drive_status'  => $driveStatus,
                'google_drive_error'   => $driveError,
            ]);

            try {
                $this->activityLogModel->logEvent([
                    'actor_id'       => $userId,
                    'event_type'     => 'SYSTEM_BACKUP_CREATED',
                    'severity'       => 'info',
                    'device_summary' => 'Full Disaster Snapshot',
                    'details'        => "Full disaster recovery backup created: {$fileName} (Database + {$mediaCount} uploads, " . number_format($fileSizeBytes) . " bytes). Cloud sync: {$driveStatus}.",
                    'metadata'       => [
                        'file_name'         => $fileName,
                        'category'          => 'full',
                        'tables_count'      => count($tables),
                        'media_count'       => $mediaCount,
                        'size_bytes'        => $fileSizeBytes,
                        'cloud_sync_status' => $driveStatus,
                    ],
                ]);
            } catch (Throwable $ignored) {}

            $finalRecord = $this->backupModel->find($backupRecordId);

            // Enforce rolling retention policy (retaining max 5 snapshots, deleting oldest 5th+)
            $retentionResult = $this->enforceRetentionLimit(5, $userId);

            $message = "Full system backup created successfully (Database + {$mediaCount} uploaded files).";
            if (!empty($retentionResult['pruned_count'])) {
                $oldestName = $retentionResult['pruned_files'][0] ?? 'oldest snapshot';
                $message .= " Retention limit enforced: oldest snapshot ({$oldestName}) was automatically recycled.";
            }

            return [
                'success'   => true,
                'message'   => $message,
                'backup'    => $finalRecord,
                'retention' => $retentionResult,
            ];
        } catch (Throwable $e) {
            if (file_exists($tempSql)) {
                @unlink($tempSql);
            }
            if (file_exists($filePath)) {
                @unlink($filePath);
            }
            log_message('error', '[BackupService::createFullBackup] ' . $e->getMessage());
            return [
                'success' => false,
                'message' => 'Full system backup failed: ' . $e->getMessage(),
                'backup'  => null,
            ];
        }
    }

    /**
     * Restore from a ZIP archive (Database SQL dump, Media files, or Full System snapshot).
     * Enforces strict Zip-Slip protection to prevent path traversal attacks.
     */
    private function executeZipRestore(string $zipFilePath, string $sourceName, ?string $userId = null): array
    {
        @set_time_limit(300);
        $zip = new \ZipArchive();
        $openResult = $zip->open($zipFilePath);

        if ($openResult !== true) {
            return [
                'success' => false,
                'message' => "Unable to read ZIP archive (error code: {$openResult}).",
            ];
        }

        $uploadBaseDir = rtrim(WRITEPATH . 'uploads', '\\/') . DIRECTORY_SEPARATOR;
        if (!is_dir($uploadBaseDir)) {
            mkdir($uploadBaseDir, 0755, true);
        }

        $sqlFileExtracted   = null;
        $restoredMediaCount = 0;
        $dbRestored         = false;

        $maxEntries     = 5000;
        $maxEntryBytes  = 50 * 1024 * 1024;  // 50MB per entry
        $maxTotalBytes  = 250 * 1024 * 1024; // 250MB total uncompressed
        $allowedExtList = ['jpg', 'jpeg', 'png', 'webp', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'txt'];

        try {
            if ($zip->numFiles > $maxEntries) {
                $zip->close();
                return [
                    'success' => false,
                    'message' => "Archive rejected: entry count ({$zip->numFiles}) exceeds maximum limit ({$maxEntries}).",
                ];
            }

            // Pre-validation pass: Zip-Slip, null bytes, ZIP-bomb caps, and extension allowlist
            $totalUncompressed = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat      = $zip->statIndex($i);
                $entryName = $stat['name'] ?? '';
                $entrySize = (int) ($stat['size'] ?? 0);

                if (str_contains($entryName, "\0") || str_contains($entryName, '..') || str_starts_with($entryName, '/') || str_starts_with($entryName, '\\')) {
                    $zip->close();
                    return [
                        'success' => false,
                        'message' => "Archive rejected: contains an invalid or malicious relative path.",
                    ];
                }

                if ($entrySize < 0 || $entrySize > $maxEntryBytes) {
                    $zip->close();
                    return [
                        'success' => false,
                        'message' => "Archive rejected: an entry exceeds the maximum uncompressed size limit.",
                    ];
                }

                $totalUncompressed += $entrySize;
                if ($totalUncompressed > $maxTotalBytes) {
                    $zip->close();
                    return [
                        'success' => false,
                        'message' => "Archive rejected: total uncompressed size exceeds the maximum safety limit.",
                    ];
                }

                if (substr($entryName, -1) === '/' || substr($entryName, -1) === '\\' || $entryName === 'manifest.json') {
                    continue;
                }

                $entryExt = strtolower(pathinfo($entryName, PATHINFO_EXTENSION));
                if ($entryExt !== 'sql' && !in_array($entryExt, $allowedExtList, true)) {
                    $zip->close();
                    return [
                        'success' => false,
                        'message' => "Archive rejected: disallowed file extension (.{$entryExt}).",
                    ];
                }
            }

            // First pass: detect if an SQL dump exists in the ZIP
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat      = $zip->statIndex($i);
                $entryName = $stat['name'];

                if (str_ends_with(strtolower($entryName), '.sql')) {
                    $tempSqlPath = $this->backupDir . 'restore_extracted_' . bin2hex(random_bytes(8)) . '.sql';
                    $content     = $zip->getFromIndex($i);
                    if ($content !== false && strlen($content) > 0) {
                        file_put_contents($tempSqlPath, $content);
                        $sqlFileExtracted = $tempSqlPath;
                        break;
                    }
                }
            }

            // Execute SQL restore first if database dump was found
            if ($sqlFileExtracted) {
                $sqlResult = $this->executeSqlRestore($sqlFileExtracted, "{$sourceName} [database.sql]", $userId);
                @unlink($sqlFileExtracted);
                $sqlFileExtracted = null;

                if (!$sqlResult['success']) {
                    $zip->close();
                    return [
                        'success' => false,
                        'message' => 'Database restoration from archive failed: ' . $sqlResult['message'],
                    ];
                }
                $dbRestored = true;
            }

            $realUploadBase = realpath($uploadBaseDir);
            if ($realUploadBase === false) {
                throw new \RuntimeException('Upload root directory could not be resolved.');
            }

            // Second pass: extract verified media uploads with strict realpath containment
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat      = $zip->statIndex($i);
                $entryName = $stat['name'];

                // Skip directories, manifest, and SQL files
                if (substr($entryName, -1) === '/' || substr($entryName, -1) === '\\') {
                    continue;
                }
                if (str_ends_with(strtolower($entryName), '.sql') || $entryName === 'manifest.json') {
                    continue;
                }

                // Normalize: strip leading 'uploads/' prefix if present
                $relPath = preg_replace('#^uploads[\\\\/]#', '', $entryName);
                if (empty($relPath)) {
                    continue;
                }

                $entryExt = strtolower(pathinfo($relPath, PATHINFO_EXTENSION));
                if (!in_array($entryExt, $allowedExtList, true)) {
                    continue;
                }

                $targetPath = $realUploadBase . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relPath);
                $targetDir  = dirname($targetPath);

                if (!is_dir($targetDir)) {
                    mkdir($targetDir, 0755, true);
                }

                $realTargetDir = realpath($targetDir);
                if ($realTargetDir === false || ($realTargetDir !== $realUploadBase && !str_starts_with($realTargetDir, $realUploadBase . DIRECTORY_SEPARATOR))) {
                    throw new \RuntimeException('Archive extraction path escapes uploads root.');
                }

                $fileData = $zip->getFromIndex($i);
                if ($fileData !== false) {
                    file_put_contents($realTargetDir . DIRECTORY_SEPARATOR . basename($targetPath), $fileData);
                    $restoredMediaCount++;
                }
            }

            $zip->close();

            // Audit log
            try {
                $this->activityLogModel->logEvent([
                    'actor_id'       => $userId,
                    'event_type'     => 'SYSTEM_RESTORE_EXECUTED',
                    'severity'       => 'warning',
                    'device_summary' => 'Disaster Recovery (ZIP)',
                    'details'        => "Archive restored from {$sourceName}: {$restoredMediaCount} media files" . ($dbRestored ? " and database tables." : "."),
                    'metadata'       => [
                        'source'      => $sourceName,
                        'db_restored' => $dbRestored,
                        'media_count' => $restoredMediaCount,
                    ],
                ]);
            } catch (Throwable $ignored) {}

            $msgParts = [];
            if ($dbRestored) {
                $msgParts[] = "Database successfully restored";
            }
            if ($restoredMediaCount > 0) {
                $msgParts[] = "{$restoredMediaCount} uploaded media/document files restored to disk";
            }
            if (empty($msgParts)) {
                $msgParts[] = "Archive processed successfully";
            }

            return [
                'success' => true,
                'message' => implode(' and ', $msgParts) . " from {$sourceName}.",
            ];
        } catch (Throwable $e) {
            if ($sqlFileExtracted && file_exists($sqlFileExtracted)) {
                @unlink($sqlFileExtracted);
            }
            $zip->close();
            log_message('error', '[BackupService::executeZipRestore] ' . $e->getMessage());

            return [
                'success' => false,
                'message' => 'Archive restoration failed: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Recursively add a directory's contents into a ZipArchive.
     * Returns total files added.
     */
    private function addDirectoryToZip(\ZipArchive $zip, string $dirPath, string $zipSubdir = ''): int
    {
        if (!is_dir($dirPath)) {
            return 0;
        }

        $count = 0;
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dirPath, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );

        foreach ($files as $file) {
            if (!$file->isFile()) {
                continue;
            }

            $filePath     = $file->getRealPath();
            $relativePath = substr($filePath, strlen(realpath($dirPath)) + 1);
            $relativePath = str_replace('\\', '/', $relativePath);

            $zipPath = !empty($zipSubdir) ? rtrim($zipSubdir, '/') . '/' . $relativePath : $relativePath;
            $zip->addFile($filePath, $zipPath);
            $count++;
        }

        return $count;
    }

    /**
     * Enforce rolling snapshot retention policy.
     * Retains at most $limit snapshots (default 5).
     * If total snapshots exceed $limit, the oldest 5th+ snapshot(s) are automatically pruned (FIFO).
     * Both local disk files, Google Drive files, and database records are removed.
     *
     * @param int $limit Maximum number of snapshots to retain (default 5)
     * @param ?string $userId Superadmin ID or null for system
     * @return array Summary of pruned backups
     */
    public function enforceRetentionLimit(int $limit = 5, ?string $userId = null): array
    {
        $limit = max(1, $limit);
        // Fetch all completed snapshots ordered by created_at DESC (newest first)
        $allBackups = $this->backupModel
            ->where('status', 'completed')
            ->orderBy('created_at', 'DESC')
            ->findAll();

        $totalCount = count($allBackups);
        if ($totalCount <= $limit) {
            return [
                'pruned_count' => 0,
                'pruned_files' => [],
            ];
        }

        // Excess snapshots starting from offset $limit (e.g. index 5 for limit 5)
        $excessBackups = array_slice($allBackups, $limit);
        $prunedFiles   = [];

        foreach ($excessBackups as $backup) {
            $backupId = (int) $backup['id'];
            $fileName = $backup['file_name'];

            $deleteResult = $this->deleteBackup($backupId, $userId);
            if ($deleteResult['success']) {
                $prunedFiles[] = $fileName;

                try {
                    $this->activityLogModel->logEvent([
                        'actor_id'       => $userId,
                        'event_type'     => 'SYSTEM_BACKUP_PURGED_RETENTION',
                        'severity'       => 'info',
                        'device_summary' => 'Snapshot Retention (FIFO)',
                        'details'        => "Automated retention policy pruned oldest snapshot: {$fileName} (enforcing {$limit}-snapshot limit).",
                        'metadata'       => [
                            'file_name'       => $fileName,
                            'retention_limit' => $limit,
                            'total_before'    => $totalCount,
                        ],
                    ]);
                } catch (Throwable $ignored) {}
            }
        }

        return [
            'pruned_count' => count($prunedFiles),
            'pruned_files' => $prunedFiles,
        ];
    }

    /**
     * Get automated backup configuration and next execution schedule.
     */
    public function getScheduleConfig(): array
    {
        $enabled        = (int) $this->settingModel->getSetting('auto_backup_enabled', '1') === 1;
        $frequency      = $this->settingModel->getSetting('auto_backup_frequency', 'weekly') ?: 'weekly';
        $day            = $this->settingModel->getSetting('auto_backup_day', 'Sunday') ?: 'Sunday';
        $time           = $this->settingModel->getSetting('auto_backup_time', '02:00') ?: '02:00';
        $lastRun        = $this->settingModel->getSetting('auto_backup_last_run', null);
        $retentionLimit = 5;

        if (!in_array($frequency, ['weekly', 'monthly'], true)) {
            $frequency = 'weekly';
        }

        $nextRun = $this->calculateNextRunTime($frequency, $day, $time);
        $isDue   = $this->isAutoBackupDue($frequency, $day, $time, $lastRun, $enabled);

        return [
            'enabled'         => $enabled,
            'frequency'       => $frequency,
            'day'             => $day,
            'time'            => $time,
            'last_run'        => $lastRun,
            'next_run'        => $nextRun,
            'is_due'          => $isDue,
            'retention_limit' => $retentionLimit,
        ];
    }

    /**
     * Update automated backup schedule configuration.
     */
    public function updateScheduleConfig(array $params, ?string $userId = null): bool
    {
        if (isset($params['enabled'])) {
            $enabledVal = !empty($params['enabled']) ? '1' : '0';
            $this->settingModel->setSetting('auto_backup_enabled', $enabledVal, 'Automated backup enabled flag');
        }

        if (!empty($params['frequency'])) {
            $freq = strtolower(trim($params['frequency']));
            if (in_array($freq, ['weekly', 'monthly'], true)) {
                $this->settingModel->setSetting('auto_backup_frequency', $freq, 'Automated backup frequency (weekly or monthly)');
            }
        }

        if (isset($params['day'])) {
            $this->settingModel->setSetting('auto_backup_day', trim((string) $params['day']), 'Automated backup execution day');
        }

        if (isset($params['time'])) {
            $this->settingModel->setSetting('auto_backup_time', trim((string) $params['time']), 'Automated backup execution time');
        }

        // Retention limit is strictly 5 snapshots
        $this->settingModel->setSetting('backup_retention_limit', '5', 'Disaster recovery rolling snapshot retention limit');

        try {
            $this->activityLogModel->logEvent([
                'actor_id'       => $userId,
                'event_type'     => 'SYSTEM_BACKUP_SCHEDULE_UPDATED',
                'severity'       => 'info',
                'device_summary' => 'Disaster Recovery Schedule',
                'details'        => "Automated backup schedule updated: Frequency=" . ($params['frequency'] ?? 'weekly') . ", Day=" . ($params['day'] ?? 'Sunday') . ", Time=" . ($params['time'] ?? '02:00'),
                'metadata'       => $params,
            ]);
        } catch (Throwable $ignored) {}

        return true;
    }

    /**
     * Calculate next run timestamp string (Y-m-d H:i:s).
     */
    public function calculateNextRunTime(string $frequency, string $day, string $time): string
    {
        $timeParts = explode(':', $time);
        $hour = isset($timeParts[0]) ? str_pad(trim($timeParts[0]), 2, '0', STR_PAD_LEFT) : '02';
        $min  = isset($timeParts[1]) ? str_pad(trim($timeParts[1]), 2, '0', STR_PAD_LEFT) : '00';
        $targetTime = "{$hour}:{$min}:00";

        if ($frequency === 'monthly') {
            $dayNum = (int) $day;
            if ($dayNum < 1 || $dayNum > 28) {
                $dayNum = 1;
            }
            $dayPad = str_pad((string) $dayNum, 2, '0', STR_PAD_LEFT);
            $thisMonthTarget = strtotime(date("Y-m-{$dayPad} {$targetTime}"));
            if ($thisMonthTarget && $thisMonthTarget > time()) {
                return date('Y-m-d H:i:s', $thisMonthTarget);
            }
            $nextMonth = date('Y-m', strtotime('+1 month'));
            return date("{$nextMonth}-{$dayPad} {$targetTime}");
        }

        // Weekly schedule (default)
        $validDays = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
        $cleanDay = ucfirst(strtolower(trim($day)));
        if (!in_array($cleanDay, $validDays, true)) {
            $cleanDay = 'Sunday';
        }

        $todayName = date('l');
        if (strcasecmp($todayName, $cleanDay) === 0) {
            $todayTarget = strtotime(date('Y-m-d') . ' ' . $targetTime);
            if ($todayTarget > time()) {
                return date('Y-m-d H:i:s', $todayTarget);
            }
        }

        return date('Y-m-d H:i:s', strtotime("next {$cleanDay} {$targetTime}"));
    }

    /**
     * Determine if an automated backup is currently due.
     */
    public function isAutoBackupDue(string $frequency, string $day, string $time, ?string $lastRun, bool $enabled): bool
    {
        if (!$enabled) {
            return false;
        }

        $now = time();

        // Never run more than once per calendar day
        if (!empty($lastRun)) {
            $lastRunDay = date('Y-m-d', strtotime($lastRun));
            if ($lastRunDay === date('Y-m-d')) {
                return false;
            }
        }

        if ($frequency === 'monthly') {
            $dayNum = (int) $day;
            if ($dayNum < 1 || $dayNum > 28) {
                $dayNum = 1;
            }
            $todayDayNum = (int) date('j');

            if (!empty($lastRun)) {
                $elapsedDays = ($now - strtotime($lastRun)) / 86400;
                if ($elapsedDays >= 28 && $todayDayNum >= $dayNum) {
                    return true;
                }
            } elseif ($todayDayNum >= $dayNum) {
                return true;
            }
            return false;
        }

        // Weekly (default)
        $validDays = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
        $cleanDay = ucfirst(strtolower(trim($day)));
        if (!in_array($cleanDay, $validDays, true)) {
            $cleanDay = 'Sunday';
        }

        $todayName = date('l');
        $isTodayScheduledDay = (strcasecmp($todayName, $cleanDay) === 0);

        if (!empty($lastRun)) {
            $elapsedDays = ($now - strtotime($lastRun)) / 86400;
            if ($elapsedDays >= 7 && $isTodayScheduledDay) {
                return true;
            }
            if ($elapsedDays >= 8) {
                // Overdue
                return true;
            }
        } elseif ($isTodayScheduledDay) {
            return true;
        }

        return false;
    }

    /**
     * Run automated scheduled backup.
     */
    public function runAutomatedBackup(bool $force = false, ?string $userId = null): array
    {
        $config = $this->getScheduleConfig();

        if (!$force && !$config['is_due']) {
            return [
                'success' => false,
                'message' => 'Automated backup is not due yet. Next scheduled run: ' . $config['next_run'],
                'config'  => $config,
            ];
        }

        $freqTitle = ucfirst($config['frequency']);
        $notes = "Automated {$freqTitle} Disaster Recovery Snapshot (Scheduled: {$config['day']} {$config['time']})";

        $result = $this->createBackup($userId, 'scheduled', $notes, 'full');

        if ($result['success']) {
            $now = date('Y-m-d H:i:s');
            $this->settingModel->setSetting('auto_backup_last_run', $now, 'Timestamp of most recent automated backup run');
            $result['message'] = "Automated {$config['frequency']} backup generated successfully. Oldest snapshot rolling retention enforced (max 5).";
        }

        return $result;
    }

    /**
     * Non-blocking check called on web requests to trigger due automated backups.
     */
    public function checkAndExecuteScheduledBackup(?string $userId = null): ?array
    {
        try {
            $config = $this->getScheduleConfig();
            if ($config['enabled'] && $config['is_due']) {
                return $this->runAutomatedBackup(false, $userId);
            }
        } catch (Throwable $e) {
            log_message('error', '[BackupService::checkAndExecuteScheduledBackup] ' . $e->getMessage());
        }
        return null;
    }

    /**
     * Ensure at least $targetCount (default 5) disaster recovery snapshots exist in the system.
     * Generates the missing baseline full snapshots if fewer than 5 exist.
     */
    public function seedBaselineSnapshots(int $targetCount = 5, ?string $userId = null): array
    {
        $targetCount   = max(1, min(10, $targetCount));
        $existingCount = (int) $this->backupModel->where('status', 'completed')->countAllResults(false);

        if ($existingCount >= $targetCount) {
            return [
                'success'       => true,
                'message'       => "Disaster recovery readiness standard already satisfied ({$existingCount}/{$targetCount} snapshots available).",
                'created_count' => 0,
                'total_count'   => $existingCount,
            ];
        }

        $needed       = $targetCount - $existingCount;
        $createdCount = 0;

        for ($i = 1; $i <= $needed; $i++) {
            $slotNumber = $existingCount + $i;
            $notes = "Disaster Recovery Baseline Snapshot (Snapshot {$slotNumber} of {$targetCount} - Adviser Standard)";
            $res = $this->createBackup($userId, 'manual', $notes, 'full');
            if ($res['success']) {
                $createdCount++;
            }
            if ($i < $needed) {
                sleep(1);
            }
        }

        $this->enforceRetentionLimit($targetCount, $userId);
        $finalCount = (int) $this->backupModel->where('status', 'completed')->countAllResults(false);

        return [
            'success'       => true,
            'message'       => "Generated {$createdCount} baseline snapshot(s). Disaster recovery requirement of {$targetCount} snapshots is now fulfilled.",
            'created_count' => $createdCount,
            'total_count'   => $finalCount,
        ];
    }
}
