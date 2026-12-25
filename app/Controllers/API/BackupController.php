<?php

namespace App\Controllers\API;

use App\Controllers\BaseController;
use App\Libraries\BackupService;
use App\Libraries\GoogleDriveService;
use App\Models\SystemBackupModel;
use App\Models\SystemSettingModel;
use CodeIgniter\HTTP\ResponseInterface;
use Throwable;

/**
 * BackupController
 *
 * REST API Controller for managing database backups, on-demand dumps,
 * Google Drive synchronization, and safe database restorations.
 * Restricted to superadmin.
 */
class BackupController extends BaseController
{
    private BackupService $backupService;
    private GoogleDriveService $driveService;
    private SystemBackupModel $backupModel;
    private SystemSettingModel $settingModel;

    public function __construct()
    {
        $this->backupService = new BackupService();
        $this->driveService  = new GoogleDriveService();
        $this->backupModel   = new SystemBackupModel();
        $this->settingModel  = new SystemSettingModel();
    }

    /**
     * List all database backups, aggregate statistics, and Google Drive connection status.
     * GET /api/v1/superadmin/backups
     * Strictly read-only: scheduled backups are executed via CLI cron (`backup:auto`)
     * or async POST /superadmin/backups/auto-run triggered by the UI when schedule.is_due is true.
     */
    public function index(): ResponseInterface
    {
        try {
            $backups  = $this->backupModel->getBackupsWithUser();
            $stats    = $this->backupModel->getBackupStats();
            $schedule = $this->backupService->getScheduleConfig();

            // Enrich each backup with file presence check
            foreach ($backups as &$b) {
                $b['local_exists'] = file_exists($b['file_path']);
            }
            unset($b);

            // Cache external Google Drive connection probe for 60s to keep GET fast
            $driveCacheKey = 'gdrive_connection_status';
            $gdriveTest = null;
            try {
                $cachedDrive = cache()->get($driveCacheKey);
                if (is_array($cachedDrive) && array_key_exists('success', $cachedDrive)) {
                    $gdriveTest = $cachedDrive;
                }
            } catch (Throwable $e) {
                // fall through
            }
            if ($gdriveTest === null) {
                $gdriveTest = $this->driveService->testConnection();
                try {
                    cache()->save($driveCacheKey, $gdriveTest, 60);
                } catch (Throwable $e) {
                    // non-fatal
                }
            }
            $folderId    = $this->settingModel->getSetting('google_drive_folder_id', env('GOOGLE_DRIVE_FOLDER_ID') ?: '');
            $authType    = $this->driveService->getAuthType();
            $backendUrl  = rtrim(env('app.baseURL', config('App')->baseURL ?? 'http://localhost:8080'), '/');
            $redirectUri = $backendUrl . '/api/v1/superadmin/backups/google-oauth-callback';

            // Retrieve dedicated backup & restore activity logs for disaster recovery audit trail
            $recentLogs = [];
            try {
                $recentLogs = (new \App\Models\AccountActivityLogModel())
                    ->select('account_activity_logs.*, CONCAT(users.first_name, " ", users.last_name) as actor_name')
                    ->join('users', 'users.id = account_activity_logs.actor_id', 'left')
                    ->whereIn('account_activity_logs.event_type', [
                        'SYSTEM_BACKUP_CREATED',
                        'SYSTEM_RESTORE_EXECUTED',
                        'SYSTEM_BACKUP_SYNCED',
                        'SYSTEM_BACKUP_DELETED',
                        'SYSTEM_BACKUP_PURGED_RETENTION',
                        'SYSTEM_BACKUP_SCHEDULE_UPDATED',
                    ])
                    ->orderBy('account_activity_logs.created_at', 'DESC')
                    ->limit(100)
                    ->findAll();
            } catch (Throwable $logErr) {
                // Non-blocking log query failure
            }

            return $this->successResponse('Backups retrieved successfully.', [
                'backups'         => $backups,
                'stats'           => $stats,
                'schedule'        => $schedule,
                'retention_limit' => 5,
                'recent_logs'     => $recentLogs,
                'google_drive' => [
                    'is_configured'         => $this->driveService->isConfigured(),
                    'connected'             => $gdriveTest['success'] ?? false,
                    'message'               => $gdriveTest['message'] ?? 'Not connected',
                    'auth_type'             => $authType,
                    'folder_id'             => $folderId,
                    'service_account_email' => $this->driveService->getServiceAccountEmail(),
                    'account_email'         => $this->driveService->getAccountEmail(),
                    'account_name'          => $this->driveService->getAccountName(),
                    'storage_limit'         => $this->driveService->getStorageLimit(),
                    'storage_usage'         => $this->driveService->getStorageUsage(),
                    'client_id'             => $this->settingModel->getSetting('google_drive_client_id') ?: '',
                    'redirect_uri'          => $redirectUri,
                ],
            ]);
        } catch (Throwable $e) {
            log_message('error', 'BackupController::index error: ' . $e->getMessage());
            return $this->errorResponse('Failed to retrieve backups.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Create an on-demand full system snapshot (database + media) and sync to Google Drive.
     * POST /api/v1/superadmin/backups
     */
    public function create(): ResponseInterface
    {
        try {
            $userId   = $this->currentUserId();
            $body     = $this->request->getJSON(true) ?? [];
            $notes    = trim($body['notes'] ?? 'Manual on-demand full snapshot');
            $category = 'full'; // Unified full snapshot by standard to avoid restore conflicts

            $result = $this->backupService->createBackup($userId, 'manual', $notes, $category);

            if (!$result['success']) {
                return $this->errorResponse($result['message'], [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
            }

            return $this->successResponse($result['message'], [
                'backup' => $result['backup'],
            ], ResponseInterface::HTTP_CREATED);
        } catch (Throwable $e) {
            log_message('error', 'BackupController::create error: ' . $e->getMessage());
            return $this->errorResponse('Failed to initiate backup.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Restore database from an existing backup entry from selected storage (Local or Google Drive).
     * POST /api/v1/superadmin/backups/(:num)/restore
     */
    public function restore(int $id): ResponseInterface
    {
        if ($id <= 0) {
            return $this->restoreLatest();
        }

        try {
            $body         = $this->request->getJSON(true) ?? [];
            $confirmation = trim($body['confirmation'] ?? '');
            $source       = trim($body['source'] ?? 'auto'); // 'local' | 'google_drive' | 'auto'

            if ($confirmation !== 'CONFIRM RESTORE') {
                return $this->errorResponse(
                    'Restoration aborted. You must type CONFIRM RESTORE to execute this operation.',
                    [],
                    ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
                );
            }

            if (!$this->settingModel->isMaintenanceActive()) {
                return $this->errorResponse(
                    'Restoration aborted. Website maintenance mode must be active before executing system restoration.',
                    [],
                    ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
                );
            }

            $userId = $this->currentUserId();
            $result = $this->backupService->restoreBackup($id, $userId, $source);

            if (!$result['success']) {
                return $this->errorResponse($result['message'], [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
            }

            return $this->successResponse($result['message']);
        } catch (Throwable $e) {
            log_message('error', 'BackupController::restore error: ' . $e->getMessage());
            return $this->errorResponse('Restoration failed due to an internal error.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Restore the latest database and media snapshot from selected storage (Local or Google Drive).
     * Automatically extracts and restores the latest snapshot, preferring the newest file version.
     * POST /api/v1/superadmin/backups/restore-latest
     */
    public function restoreLatest(): ResponseInterface
    {
        try {
            $body         = $this->request->getJSON(true) ?? [];
            $confirmation = trim($body['confirmation'] ?? '');
            $source       = trim($body['source'] ?? 'auto'); // 'local' | 'google_drive' | 'auto'

            if ($confirmation !== 'CONFIRM RESTORE') {
                return $this->errorResponse(
                    'Restoration aborted. You must type CONFIRM RESTORE to execute this operation.',
                    [],
                    ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
                );
            }

            if (!$this->settingModel->isMaintenanceActive()) {
                return $this->errorResponse(
                    'Restoration aborted. Website maintenance mode must be active before executing system restoration.',
                    [],
                    ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
                );
            }

            $userId = $this->currentUserId();
            $result = $this->backupService->restoreLatestSnapshot($userId, $source);

            if (!$result['success']) {
                return $this->errorResponse($result['message'], [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
            }

            return $this->successResponse($result['message']);
        } catch (Throwable $e) {
            log_message('error', 'BackupController::restoreLatest error: ' . $e->getMessage());
            return $this->errorResponse('Restoration failed due to an internal error.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Restore database and/or media from an uploaded .gsobak snapshot archive.
     * POST /api/v1/superadmin/backups/restore-upload
     */
    public function restoreUpload(): ResponseInterface
    {
        try {
            $confirmation = trim($this->request->getPost('confirmation') ?? '');
            if ($confirmation !== 'CONFIRM RESTORE') {
                return $this->errorResponse(
                    'Restoration aborted. You must type CONFIRM RESTORE to execute this operation.',
                    [],
                    ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
                );
            }

            if (!$this->settingModel->isMaintenanceActive()) {
                return $this->errorResponse(
                    'Restoration aborted. Website maintenance mode must be active before executing system restoration.',
                    [],
                    ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
                );
            }

            $file = $this->request->getFile('backup_file');
            if (!$file || !$file->isValid()) {
                return $this->errorResponse(
                    $file ? $file->getErrorString() : 'No backup file uploaded.',
                    [],
                    ResponseInterface::HTTP_BAD_REQUEST
                );
            }

            $extension = strtolower($file->getClientExtension());
            if ($extension !== 'gsobak') {
                return $this->errorResponse(
                    'Invalid file type. Only signed, encrypted GSO system backup archives (.gsobak) are accepted.',
                    [],
                    ResponseInterface::HTTP_BAD_REQUEST
                );
            }

            $userId = $this->currentUserId();
            $result = $this->backupService->restoreFromUpload(
                $file->getTempName(),
                $file->getClientName(),
                $userId
            );

            if (!$result['success']) {
                return $this->errorResponse($result['message'], [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
            }

            return $this->successResponse($result['message']);
        } catch (Throwable $e) {
            log_message('error', 'BackupController::restoreUpload error: ' . $e->getMessage());
            return $this->errorResponse('Upload restoration failed due to an internal error.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Download backup file (.sql).
     * GET /api/v1/superadmin/backups/(:num)/download
     */
    public function download(int $id): ResponseInterface
    {
        try {
            $backup = $this->backupModel->find($id);
            if (!$backup) {
                return $this->notFoundResponse('Backup record');
            }

            $filePath = $backup['file_path'];

            // If local file is missing but exists in Google Drive, download it first
            if (!file_exists($filePath)) {
                if (!empty($backup['google_drive_file_id']) && $this->driveService->isConfigured()) {
                    $dl = $this->driveService->downloadFile($backup['google_drive_file_id'], $filePath);
                    if (!$dl['success']) {
                        return $this->errorResponse('Failed to download from Google Drive: ' . $dl['error'], [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
                    }
                } else {
                    return $this->errorResponse('Backup file is not available on disk or cloud.', [], ResponseInterface::HTTP_NOT_FOUND);
                }
            }

            return $this->response->download($filePath, null)->setFileName($backup['file_name']);
        } catch (Throwable $e) {
            log_message('error', 'BackupController::download error: ' . $e->getMessage());
            return $this->errorResponse('Download failed due to an internal error.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Retry/Sync backup to Google Drive.
     * POST /api/v1/superadmin/backups/(:num)/sync-gdrive
     */
    public function syncGoogleDrive(int $id): ResponseInterface
    {
        try {
            $result = $this->backupService->syncToGoogleDrive($id);
            if (!$result['success']) {
                return $this->errorResponse($result['message'], [], ResponseInterface::HTTP_BAD_REQUEST);
            }

            return $this->successResponse($result['message'], [
                'file_id'  => $result['file_id'] ?? null,
                'web_link' => $result['web_link'] ?? null,
            ]);
        } catch (Throwable $e) {
            log_message('error', 'BackupController::syncGoogleDrive error: ' . $e->getMessage());
            return $this->errorResponse('Google Drive sync failed.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Delete backup locally and from Google Drive.
     * DELETE /api/v1/superadmin/backups/(:num)
     */
    public function delete(int $id): ResponseInterface
    {
        try {
            $userId = $this->currentUserId();
            $result = $this->backupService->deleteBackup($id, $userId);

            if (!$result['success']) {
                return $this->errorResponse($result['message'], [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
            }

            return $this->successResponse($result['message']);
        } catch (Throwable $e) {
            log_message('error', 'BackupController::delete error: ' . $e->getMessage());
            return $this->errorResponse('Deletion failed.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Test Google Drive connection.
     * GET /api/v1/superadmin/backups/gdrive-status
     */
    public function getGoogleDriveStatus(): ResponseInterface
    {
        $status = $this->driveService->testConnection();
        return $this->successResponse('Google Drive status check completed.', $status);
    }

    /**
     * Generate Google OAuth Authorization URL for Superadmin to authenticate personal Google Drive.
     * POST /api/v1/superadmin/backups/gdrive-oauth-url
     */
    public function getGoogleOAuthUrl(): ResponseInterface
    {
        try {
            $body         = $this->request->getJSON(true) ?? [];
            $clientId     = trim((string) ($body['client_id'] ?? ''));
            $clientSecret = trim((string) ($body['client_secret'] ?? ''));
            $folderId     = trim((string) ($body['folder_id'] ?? ''));

            if (empty($clientId)) {
                $clientId = (string) ($this->settingModel->getSetting('google_drive_client_id') ?? '');
            }
            if (empty($clientSecret)) {
                $clientSecret = (string) ($this->settingModel->getSetting('google_drive_client_secret') ?? '');
            }
            if (empty($folderId)) {
                $folderId = (string) ($this->settingModel->getSetting('google_drive_folder_id') ?? '');
            }

            if (empty($clientId) || empty($clientSecret)) {
                return $this->errorResponse('Google OAuth Client ID and Client Secret are required before authorizing.', [], ResponseInterface::HTTP_BAD_REQUEST);
            }

            // Persist clientId and encrypted clientSecret so callback can use them
            $this->settingModel->setSetting('google_drive_client_id', $clientId, 'Google OAuth 2.0 Client ID');
            $this->settingModel->setSetting('google_drive_client_secret', $clientSecret, 'Google OAuth 2.0 Client Secret');
            if (!empty($folderId)) {
                $this->settingModel->setSetting('google_drive_folder_id', $folderId, 'Target Google Drive Folder ID');
            }

            $backendUrl  = rtrim(env('app.baseURL', config('App')->baseURL ?? 'http://localhost:8080'), '/');
            $redirectUri = $backendUrl . '/api/v1/superadmin/backups/google-oauth-callback';

            // Cryptographically random, single-use, server-stored CSRF state nonce bound to current Superadmin
            $state = bin2hex(random_bytes(32));
            \Config\Services::cache()->save(
                'gdrive_oauth_state_' . $state,
                [
                    'user_id'   => (string) $this->currentUserId(),
                    'folder_id' => $folderId,
                ],
                600
            );

            $authUrl = $this->driveService->createOAuthAuthUrl($clientId, $clientSecret, $redirectUri, $state);

            return $this->successResponse('OAuth URL generated successfully.', [
                'auth_url'     => $authUrl,
                'redirect_uri' => $redirectUri,
            ]);
        } catch (Throwable $e) {
            log_message('error', 'BackupController::getGoogleOAuthUrl error: ' . $e->getMessage());
            return $this->errorResponse('Failed generating OAuth URL.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Google OAuth 2.0 Callback endpoint.
     * GET /api/v1/superadmin/backups/google-oauth-callback
     */
    public function googleOAuthCallback(): ResponseInterface
    {
        $frontendUrl = rtrim(env('APP_FRONTEND_URL', 'http://localhost:5173'), '/');

        $error = $this->request->getGet('error');
        if (!empty($error)) {
            $desc = $this->request->getGet('error_description') ?: $error;
            return redirect()->to($frontendUrl . '/superadmin/backups?oauth_error=' . urlencode($desc));
        }

        $code  = (string) ($this->request->getGet('code') ?? '');
        $state = (string) ($this->request->getGet('state') ?? '');

        if ($code === '') {
            return redirect()->to($frontendUrl . '/superadmin/backups?oauth_error=' . urlencode('Missing OAuth authorization code from Google.'));
        }

        if ($state === '' || !ctype_xdigit($state) || strlen($state) !== 64) {
            return redirect()->to($frontendUrl . '/superadmin/backups?oauth_error=' . urlencode('Invalid or missing OAuth state nonce.'));
        }

        $cache    = \Config\Services::cache();
        $cacheKey = 'gdrive_oauth_state_' . $state;
        $cached   = $cache->get($cacheKey);
        $cache->delete($cacheKey); // Single-use consumption

        if (!is_array($cached) || empty($cached['user_id']) || (string) $cached['user_id'] !== (string) $this->currentUserId()) {
            return redirect()->to($frontendUrl . '/superadmin/backups?oauth_error=' . urlencode('Invalid or expired OAuth state nonce. Please restart authorization.'));
        }

        try {
            $clientId     = (string) $this->settingModel->getSetting('google_drive_client_id');
            $clientSecret = (string) $this->settingModel->getSetting('google_drive_client_secret');
            $backendUrl   = rtrim(env('app.baseURL', config('App')->baseURL ?? 'http://localhost:8080'), '/');
            $redirectUri  = $backendUrl . '/api/v1/superadmin/backups/google-oauth-callback';

            if (empty($clientId) || empty($clientSecret)) {
                return redirect()->to($frontendUrl . '/superadmin/backups?oauth_error=' . urlencode('Stored OAuth Client ID or Secret was not found.'));
            }

            $tokens = $this->driveService->exchangeOAuthCode($clientId, $clientSecret, $redirectUri, $code);

            if (isset($tokens['error'])) {
                $errDesc = $tokens['error_description'] ?? $tokens['error'];
                return redirect()->to($frontendUrl . '/superadmin/backups?oauth_error=' . urlencode($errDesc));
            }

            if (!empty($tokens['refresh_token'])) {
                $this->settingModel->setSetting('google_drive_refresh_token', $tokens['refresh_token'], 'Google Drive OAuth 2.0 Refresh Token');
            } elseif (!$this->settingModel->getSetting('google_drive_refresh_token')) {
                return redirect()->to($frontendUrl . '/superadmin/backups?oauth_error=' . urlencode('Google did not return a refresh token. Please re-authorize with consent prompt.'));
            }

            $this->settingModel->setSetting('google_drive_auth_type', 'oauth', 'Active Google Drive Authentication Method');

            if (!empty($cached['folder_id'])) {
                $this->settingModel->setSetting('google_drive_folder_id', trim((string) $cached['folder_id']), 'Target Google Drive Folder ID');
            }

            // Test connection to populate account email & refresh cache
            $newService   = new GoogleDriveService();
            $test         = $newService->testConnection();
            try {
                cache()->save('gdrive_connection_status', $test, 60);
            } catch (Throwable $ce) {
                // non-fatal
            }
            $accountEmail = $test['account_email'] ?? '';

            $redirectParam = 'oauth_success=1';
            if (!empty($accountEmail)) {
                $redirectParam .= '&account_email=' . urlencode($accountEmail);
            }

            return redirect()->to($frontendUrl . '/superadmin/backups?' . $redirectParam);
        } catch (Throwable $e) {
            log_message('error', 'BackupController::googleOAuthCallback error: ' . $e->getMessage());
            return redirect()->to($frontendUrl . '/superadmin/backups?oauth_error=' . urlencode('OAuth callback failed due to an internal error.'));
        }
    }

    /**
     * Update Google Drive Configuration (OAuth or Service Account).
     * POST /api/v1/superadmin/backups/gdrive-config
     */
    public function updateGoogleDriveConfig(): ResponseInterface
    {
        try {
            $authType     = $this->request->getPost('auth_type');
            $folderId     = $this->request->getPost('folder_id');
            $clientId     = $this->request->getPost('client_id');
            $clientSecret = $this->request->getPost('client_secret');
            $refreshToken = $this->request->getPost('refresh_token');
            $jsonRaw      = $this->request->getPost('credentials_json');

            // Also support JSON request payload
            if ($folderId === null && $jsonRaw === null && $clientId === null) {
                $body         = $this->request->getJSON(true) ?? [];
                $authType     = $body['auth_type'] ?? null;
                $folderId     = $body['folder_id'] ?? null;
                $clientId     = $body['client_id'] ?? null;
                $clientSecret = $body['client_secret'] ?? null;
                $refreshToken = $body['refresh_token'] ?? null;
                $jsonRaw      = $body['credentials_json'] ?? null;
            }

            // Check if file was uploaded
            $uploadedKeyFile = $this->request->getFile('credentials_file');
            if ($uploadedKeyFile && $uploadedKeyFile->isValid()) {
                $jsonRaw = file_get_contents($uploadedKeyFile->getTempName());
            }

            // Auto-detect JSON format (Service Account vs OAuth Client JSON)
            if (!empty($jsonRaw)) {
                $decoded = json_decode($jsonRaw, true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                    if (!empty($decoded['type']) && $decoded['type'] === 'service_account') {
                        $authType = 'service_account';
                        $this->settingModel->setSetting(
                            'google_drive_credentials_json',
                            $jsonRaw,
                            'Google Cloud Service Account JSON credentials'
                        );
                    } elseif (!empty($decoded['web']) || !empty($decoded['installed'])) {
                        $oauthData    = $decoded['web'] ?? $decoded['installed'];
                        $authType     = 'oauth';
                        $clientId     = $oauthData['client_id'] ?? $clientId;
                        $clientSecret = $oauthData['client_secret'] ?? $clientSecret;
                    }
                }
            }

            if (!empty($authType)) {
                $this->settingModel->setSetting('google_drive_auth_type', $authType, 'Active Google Drive Authentication Method');
            }

            if ($folderId !== null) {
                $this->settingModel->setSetting(
                    'google_drive_folder_id',
                    trim($folderId),
                    'Target Google Drive folder ID for backup files'
                );
            }

            if (!empty($clientId)) {
                $this->settingModel->setSetting('google_drive_client_id', trim($clientId), 'Google OAuth 2.0 Client ID');
            }

            if (!empty($clientSecret)) {
                $this->settingModel->setSetting('google_drive_client_secret', trim($clientSecret), 'Google OAuth 2.0 Client Secret');
            }

            if (!empty($refreshToken)) {
                $this->settingModel->setSetting('google_drive_refresh_token', trim($refreshToken), 'Google OAuth 2.0 Refresh Token');
                $this->settingModel->setSetting('google_drive_auth_type', 'oauth', 'Active Google Drive Authentication Method');
            }

            // Re-instantiate service to test & refresh cache
            $newService = new GoogleDriveService();
            $testResult = $newService->testConnection();
            try {
                cache()->save('gdrive_connection_status', $testResult, 60);
            } catch (Throwable $ce) {
                // non-fatal
            }

            return $this->successResponse('Google Drive configuration updated successfully.', [
                'test' => $testResult,
            ]);
        } catch (Throwable $e) {
            log_message('error', 'BackupController::updateGoogleDriveConfig error: ' . $e->getMessage());
            return $this->errorResponse('Failed to update Google Drive configuration.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Get automated backup schedule configuration.
     * GET /api/v1/superadmin/backups/schedule
     */
    public function getSchedule(): ResponseInterface
    {
        try {
            $config = $this->backupService->getScheduleConfig();
            return $this->successResponse('Automated backup schedule retrieved.', [
                'schedule' => $config,
            ]);
        } catch (Throwable $e) {
            log_message('error', 'BackupController::getSchedule error: ' . $e->getMessage());
            return $this->errorResponse('Failed to retrieve backup schedule.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Update automated backup schedule configuration.
     * POST /api/v1/superadmin/backups/schedule
     */
    public function updateSchedule(): ResponseInterface
    {
        try {
            $body   = $this->request->getJSON(true) ?? [];
            $userId = $this->currentUserId();

            $updated = $this->backupService->updateScheduleConfig($body, $userId);
            if (!$updated) {
                return $this->errorResponse('Failed to update automated backup schedule.', [], ResponseInterface::HTTP_BAD_REQUEST);
            }

            $newConfig = $this->backupService->getScheduleConfig();
            return $this->successResponse('Automated backup schedule updated successfully.', [
                'schedule' => $newConfig,
            ]);
        } catch (Throwable $e) {
            log_message('error', 'BackupController::updateSchedule error: ' . $e->getMessage());
            return $this->errorResponse('Failed to update backup schedule.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Trigger scheduled or forced automated backup run.
     * POST /api/v1/superadmin/backups/auto-run
     */
    public function runAutoBackup(): ResponseInterface
    {
        try {
            $body   = $this->request->getJSON(true) ?? [];
            $force  = (bool) ($body['force'] ?? true);
            $userId = $this->currentUserId();

            $result = $this->backupService->runAutomatedBackup($force, $userId);

            if (!$result['success']) {
                return $this->errorResponse($result['message'], $result, ResponseInterface::HTTP_BAD_REQUEST);
            }

            return $this->successResponse($result['message'], [
                'backup'   => $result['backup'] ?? null,
                'schedule' => $this->backupService->getScheduleConfig(),
            ]);
        } catch (Throwable $e) {
            log_message('error', 'BackupController::runAutoBackup error: ' . $e->getMessage());
            return $this->errorResponse('Failed to run automated backup.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Generate baseline snapshots to fulfill the 5-snapshot disaster recovery standard.
     * POST /api/v1/superadmin/backups/seed-snapshots
     */
    public function seedSnapshots(): ResponseInterface
    {
        try {
            $body   = $this->request->getJSON(true) ?? [];
            $target = (int) ($body['target'] ?? 5);
            $userId = $this->currentUserId();

            $result = $this->backupService->seedBaselineSnapshots($target, $userId);

            return $this->successResponse($result['message'], [
                'created_count' => $result['created_count'],
                'total_count'   => $result['total_count'],
            ]);
        } catch (Throwable $e) {
            log_message('error', 'BackupController::seedSnapshots error: ' . $e->getMessage());
            return $this->errorResponse('Failed to generate baseline snapshots.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }
    }
}
