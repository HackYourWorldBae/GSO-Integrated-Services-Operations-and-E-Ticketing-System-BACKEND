<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

// ============================================================================
// API v1 Routes — GSO Integrated Services Operations & E-Ticketing System
// ============================================================================

$routes->group('api/v1', ['namespace' => 'App\Controllers\API'], function ($routes) {

    // --------------------------------------------------------------------------
    // 1. PUBLIC ROUTES (No Auth Required)
    // --------------------------------------------------------------------------

    // Authentication (Rate limited: max 10 login/register attempts per minute per IP to prevent abuse)
    $routes->post('auth/login',    'AuthController::login',    ['filter' => 'throttle:10,60']);
    $routes->post('auth/register', 'AuthController::register', ['filter' => 'throttle:10,60']);

    // Multifactor Authentication (MFA with Email OTP)
    $routes->post('auth/verify-mfa', 'AuthController::verifyMfa', ['filter' => 'throttle:10,60']);
    $routes->post('auth/resend-mfa', 'AuthController::resendMfa', ['filter' => 'throttle:5,60']);

    // Password Recovery via Email Link (Rate limited to prevent abuse)
    $routes->post('auth/forgot-password',    'PasswordRecoveryController::forgotPassword',   ['filter' => 'throttle:5,60']);
    $routes->post('auth/verify-reset-token', 'PasswordRecoveryController::verifyResetToken', ['filter' => 'throttle:15,60']);
    $routes->post('auth/reset-password',     'PasswordRecoveryController::resetPassword',    ['filter' => 'throttle:5,60']);

    // Public Scheduled Projects Announcements (FGMU & LEAU)
    $routes->get('projects',          'TicketController::getProjects', ['filter' => 'throttle:60,60']);
    $routes->get('projects/archives', 'TicketController::getProjectArchives', ['filter' => 'throttle:60,60']);

    // System Maintenance Status (Public, throttled)
    $routes->get('auth/maintenance-status',   'AuthController::maintenanceStatus', ['filter' => 'throttle:60,60']);

    // System Health & Connectivity Probe (Public, throttled)
    $routes->get('health', function() {
        return response()->setStatusCode(200)->setJSON([
            'status'    => 'ok',
            'version'   => '1.0.8-personnel-fix',
            'timestamp' => time(),
            'service'   => 'GSO E-Ticketing System API'
        ]);
    }, ['filter' => 'throttle:60,60']);

    // --------------------------------------------------------------------------
    // 2. PROTECTED ROUTES (Require JWT & Rate Limiting)
    // --------------------------------------------------------------------------

    $routes->group('', ['filter' => ['jwt', 'throttle:120,60']], function ($routes) {

        // -- Auth --
        $routes->post('auth/logout',          'AuthController::logout');
        $routes->get('auth/me',               'AuthController::me');
        $routes->get('auth/check-session',    'AuthController::checkSession');
        $routes->patch('auth/profile',        'UserProfileController::updateProfile');
        $routes->post('auth/change-password', 'UserProfileController::changePassword');
        $routes->post('auth/avatar',          'UserProfileController::uploadAvatar');
        $routes->get('auth/avatar/(:segment)','UserProfileController::getAvatar/$1');
        $routes->get('auth/id-card/(:segment)','UserProfileController::getIdCard/$1');
        $routes->get('auth/id-selfie/(:segment)','UserProfileController::getIdSelfie/$1');
        $routes->post('auth/signature',          'UserProfileController::uploadSignature');
        $routes->delete('auth/signature',        'UserProfileController::deleteSignature');
        $routes->get('auth/signature/(:segment)','UserProfileController::getSignature/$1');
        $routes->get('auth/document-signatures', 'UserProfileController::getDocumentSignatures');
        $routes->get('auth/security-summary',    'UserProfileController::securitySummary');

        // -- Two-Factor Authentication (2FA Setup & Security Controls) --
        $routes->post('auth/2fa/send-otp',    'AuthController::send2faSetupOtp');
        $routes->post('auth/2fa/resend-otp',  'AuthController::resend2faSetupOtp');
        $routes->post('auth/2fa/verify-otp',  'AuthController::verify2faSetupOtp');
        $routes->post('auth/2fa/disable',     'AuthController::disable2fa');

        // -- Sub-Unit Head Delegation & Coverage (Acting Unit Head) --
        $routes->get('auth/delegation/units',    'DirectorDelegationController::getDelegationUnits');
        $routes->post('auth/assume-unit-head',   'DirectorDelegationController::assumeUnitHead');
        $routes->post('auth/revert-unit-head',   'DirectorDelegationController::revertUnitHead');

        // -- Ticket Intake (Users / Requestors) --
        $routes->post('tickets/intake',           'TicketController::submitIntake');
        $routes->get('tickets/my-requests',       'TicketController::myRequests');
        $routes->get('tickets/completed',         'TicketController::completedRequests');
        $routes->patch('tickets/(:segment)/cancel','TicketController::cancel/$1');
        $routes->patch('tickets/(:segment)/confirm-materials','TicketActionController::confirmRequestorMaterials/$1');
        $routes->get('tickets/(:segment)',        'TicketQueueController::show/$1');
        $routes->get('tickets/(:segment)/logs',   'TicketQueueController::logs/$1');

        // -- Ticket Attachments & Verification --
        $routes->post('tickets/(:segment)/attachments',     'TicketAttachmentController::uploadAttachment/$1');
        $routes->get('attachments/(:num)',                  'TicketAttachmentController::downloadAttachment/$1');
        $routes->post('tickets/(:segment)/accomplishment',  'TicketAttachmentController::uploadAccomplishment/$1', ['filter' => 'role:admin,worker']);
        $routes->get('tickets/(:segment)/accomplishment',   'TicketAttachmentController::downloadAccomplishment/$1');
        $routes->match(['post', 'patch'], 'tickets/(:segment)/verify-close', 'TicketActionController::verifyAndClose/$1', ['filter' => 'role:admin,director,student,employee,superadmin']);

        // -- Ticket Queues (Per Unit — Admin, Director, Superadmin) --
        $routes->get('tickets/queue/(:segment)',          'TicketQueueController::pendingQueue/$1',   ['filter' => 'role:admin,director,superadmin']);
        $routes->get('tickets/delayed-approval/(:segment)','TicketQueueController::delayedApprovalQueue/$1', ['filter' => 'role:admin,director,superadmin']);
        $routes->get('tickets/dispatch/(:segment)',       'TicketQueueController::dispatchQueue/$1',  ['filter' => 'role:admin,director,superadmin']);
        $routes->get('tickets/active/(:segment)',         'TicketQueueController::activeTickets/$1',  ['filter' => 'role:admin,director,superadmin']);
        $routes->get('tickets/archives/(:segment)',       'TicketQueueController::archives/$1',       ['filter' => 'role:admin,director,superadmin']);
        $routes->get('tickets/stats/(:segment)',          'TicketQueueController::unitStats/$1',      ['filter' => 'role:admin,director,superadmin']);

        // -- Ticket Actions (Admin & Director Roles) --
        $routes->patch('tickets/(:segment)/approve',        'TicketActionController::approve/$1',               ['filter' => 'role:admin,director']);
        $routes->patch('tickets/(:segment)/escalate-to-director', 'TicketActionController::escalateToDirector/$1', ['filter' => 'role:admin,director']);
        $routes->patch('tickets/(:segment)/deescalate',     'TicketActionController::deescalateFromDirector/$1', ['filter' => 'role:admin,director']);
        $routes->patch('tickets/(:segment)/delay-approval', 'TicketActionController::delayApproval/$1',        ['filter' => 'role:admin,director']);
        $routes->patch('tickets/(:segment)/resume-approval','TicketActionController::resumeApproval/$1',       ['filter' => 'role:admin,director']);
        $routes->patch('tickets/(:segment)/recategorize',   'TicketActionController::recategorize/$1',          ['filter' => 'role:admin,director']);
        $routes->patch('tickets/(:segment)/change-nature-of-work', 'TicketActionController::recategorize/$1',  ['filter' => 'role:admin,director']);
        $routes->patch('tickets/(:segment)/decline',        'TicketActionController::decline/$1',               ['filter' => 'role:admin,director']);
        $routes->patch('tickets/(:segment)/complete',       'TicketActionController::complete/$1',              ['filter' => 'role:admin,worker,director']);
        $routes->post('tickets/(:segment)/materials',       'TicketActionController::saveMaterials/$1',         ['filter' => 'role:admin,worker,director']);
        $routes->match(['post', 'put'], 'tickets/(:segment)/required-materials', 'TicketActionController::saveRequiredMaterials/$1', ['filter' => 'role:admin,staff,director']);
        $routes->patch('tickets/(:segment)/extend',         'TicketActionController::extendTicket/$1',          ['filter' => 'role:admin,director']);
        $routes->patch('tickets/(:segment)/reschedule',     'TicketActionController::rescheduleTicket/$1',      ['filter' => 'role:admin,director']);

        // -- FGMU & LEAU Ocular Inspection Workflow (Admin & Director Roles) --
        $routes->patch('tickets/(:segment)/set-inspection',   'TicketActionController::setUnderInspection/$1',   ['filter' => 'role:admin,director']);
        $routes->patch('tickets/(:segment)/unset-inspection', 'TicketActionController::unsetUnderInspection/$1', ['filter' => 'role:admin,director']);

        // -- SSU Incident Report Workflow (Admin & Director Roles) --
        $routes->get('tickets/investigating/(:segment)',    'TicketQueueController::investigatingQueue/$1',    ['filter' => 'role:admin,director,superadmin']);
        $routes->patch('tickets/(:segment)/investigate',   'TicketActionController::setUnderInvestigation/$1', ['filter' => 'role:admin,director']);
        $routes->patch('tickets/(:segment)/uninvestigate', 'TicketActionController::unsetUnderInvestigation/$1', ['filter' => 'role:admin,director']);
        $routes->patch('tickets/(:segment)/notation',      'TicketActionController::addNotation/$1',           ['filter' => 'role:admin,director']);
        $routes->patch('tickets/(:segment)/resolve',       'TicketActionController::resolveIncident/$1',       ['filter' => 'role:admin,director']);

        // -- Scheduled Projects Management (FGMU & LEAU Admins) --
        $routes->post('projects',              'TicketController::createProject',   ['filter' => 'role:admin']);
        $routes->patch('projects/(:segment)',  'TicketController::updateProject/$1',['filter' => 'role:admin']);

        // -- Dispatch (Admin/Unit Head only) --
        $routes->post('dispatch/assign',                         'DispatchController::assign',                  ['filter' => 'role:admin']);
        $routes->post('dispatch/start',                          'DispatchController::startJob',                ['filter' => 'role:admin,worker']);
        $routes->patch('dispatch/assignments/(:num)',             'DispatchController::updateAssignment/$1',     ['filter' => 'role:admin']);
        $routes->post('dispatch/assignments/(:num)/materials',   'DispatchController::addMaterials/$1',         ['filter' => 'role:admin']);

        // -- Borrowing Workflow (LEAU) --
        // NOTE: static segments must be declared BEFORE /borrowing/(:segment)
        // or the wildcard swallows them (e.g. "overdue" -> getByTicket).
        $routes->get('borrowing/overdue',              'BorrowingController::getOverdue',        ['filter' => 'role:admin,director,superadmin']);
        $routes->get('borrowing/overdue/(:segment)',   'BorrowingController::getOverdue/$1',     ['filter' => 'role:admin,director,superadmin']);
        $routes->get('borrowing/queue/(:segment)',     'BorrowingController::getQueue/$1',       ['filter' => 'role:admin,director,superadmin']);
        $routes->get('borrowing/(:segment)',           'BorrowingController::getByTicket/$1',    ['filter' => 'role:admin,director,student,employee,superadmin']);
        $routes->post('borrowing/mark-overdue',        'BorrowingController::markOverdue',       ['filter' => 'role:admin']);
        $routes->patch('borrowing/(:segment)/director-approve', 'BorrowingController::directorApprove/$1', ['filter' => 'role:director,admin,superadmin']);
        $routes->patch('borrowing/(:segment)/director-reject',  'BorrowingController::directorReject/$1',  ['filter' => 'role:director,admin,superadmin']);
        $routes->post('borrowing/(:segment)/assign-inventory',   'BorrowingController::assignInventory/$1',   ['filter' => 'role:admin']);
        $routes->post('borrowing/(:segment)/unassign-inventory', 'BorrowingController::unassignInventory/$1', ['filter' => 'role:admin']);
        $routes->patch('borrowing/(:segment)/ready-for-pickup',  'BorrowingController::readyForPickup/$1',   ['filter' => 'role:admin']);
        $routes->patch('borrowing/(:segment)/pickup',   'BorrowingController::pickup/$1',        ['filter' => 'role:admin']);
        $routes->patch('borrowing/(:segment)/return',   'BorrowingController::returnItem/$1',     ['filter' => 'role:admin']);
        $routes->patch('borrowing/(:segment)/cancel',   'BorrowingController::cancel/$1',         ['filter' => 'role:admin']);

        // -- Inventory Management (LEAU Admin) --
        $routes->get('inventory',                  'InventoryController::index',      ['filter' => 'role:admin,director,superadmin']);
        $routes->get('inventory/categories',       'InventoryController::categories', ['filter' => 'role:admin,director,superadmin']);
        $routes->get('inventory/stats',            'InventoryController::stats',      ['filter' => 'role:admin,director,superadmin']);
        $routes->get('inventory/(:num)',           'InventoryController::show/$1',    ['filter' => 'role:admin,director,superadmin']);
        $routes->post('inventory',                 'InventoryController::create',     ['filter' => 'role:admin']);
        $routes->put('inventory/(:num)',           'InventoryController::update/$1',  ['filter' => 'role:admin']);
        $routes->patch('inventory/(:num)',         'InventoryController::update/$1',  ['filter' => 'role:admin']);
        $routes->patch('inventory/(:num)/adjust-quantity', 'InventoryController::adjustQuantity/$1', ['filter' => 'role:admin']);
        $routes->delete('inventory/(:num)',        'InventoryController::delete/$1',  ['filter' => 'role:admin']);

        // -- Cross-Unit Collaborations (Admin / Director) --
        $routes->post('tickets/(:segment)/collaborations',           'CollaborationController::requestCollaboration/$1', ['filter' => 'role:admin,director']);
        $routes->get('tickets/(:segment)/collaborations',            'CollaborationController::getTicketCollaborations/$1');
        $routes->get('collaborations/tickets',                    'CollaborationController::collabTickets',                  ['filter' => 'role:admin,director']);
        $routes->patch('collaborations/(:num)/respond',              'CollaborationController::respondToCollaboration/$1',              ['filter' => 'role:admin,director']);
        $routes->post('collaborations/(:num)/assign-personnel',      'CollaborationController::assignPersonnel/$1',      ['filter' => 'role:admin,director']);
        $routes->patch('collaborations/(:num)/complete',             'CollaborationController::complete/$1',             ['filter' => 'role:admin,director']);
        $routes->get('collaborations/my-unit',                       'CollaborationController::myUnitCollaborations',    ['filter' => 'role:admin,director']);

        // -- Personnel Categories (Admin) --
        // NOTE: These must be declared BEFORE /personnel/(:segment) to avoid route collision
        $routes->get('personnel/categories/(:segment)',    'PersonnelController::categories/$1',      ['filter' => 'role:admin,director']);
        $routes->post('personnel/categories',             'PersonnelController::createCategory',     ['filter' => 'role:admin']);
        $routes->patch('personnel/categories/(:num)',     'PersonnelController::updateCategory/$1',  ['filter' => 'role:admin']);
        $routes->delete('personnel/categories/(:num)',    'PersonnelController::deleteCategory/$1',  ['filter' => 'role:admin']);

        // -- Personnel Dashboard (Worker, Admin, Superadmin) --
        // NOTE: Static routes must precede wildcard /personnel/(:segment)
        $routes->get('personnel/my-dashboard',             'PersonnelController::myDashboard',        ['filter' => 'role:worker,admin,director,superadmin']);
        $routes->get('worker/dashboard',                   'PersonnelController::myDashboard',        ['filter' => 'role:worker,admin,director,superadmin']);
        $routes->post('personnel/(:segment)/create-account', 'PersonnelController::createAccount/$1', ['filter' => 'role:admin,superadmin']);

        // -- Personnel (Admin) --
        $routes->get('personnel/(:segment)',             'PersonnelController::byUnit/$1',      ['filter' => 'role:admin,director']);
        $routes->get('personnel/(:segment)/available',  'PersonnelController::available/$1',   ['filter' => 'role:admin']);
        $routes->patch('personnel/(:segment)/status',   'PersonnelController::updateStatus/$1',['filter' => 'role:admin']);
        $routes->post('personnel',                       'PersonnelController::create',         ['filter' => 'role:admin']);
        $routes->put('personnel/(:segment)',             'PersonnelController::update/$1',      ['filter' => 'role:admin']);
        $routes->delete('personnel/(:segment)',          'PersonnelController::delete/$1',      ['filter' => 'role:admin']);

        // -- Feedback (Requestors: student, employee, admin, staff, director) --
        $routes->post('feedback',              'FeedbackController::submit',      ['filter' => 'role:student,employee,admin,staff,director,superadmin,worker']);
        $routes->get('feedback/(:segment)',    'FeedbackController::show/$1');

        // -- Director Analytics --
        $routes->get('director/analytics',           'DirectorController::analytics',        ['filter' => 'role:director,superadmin']);
        $routes->get('director/analytics/(:segment)','DirectorController::unitAnalytics/$1', ['filter' => 'role:director,superadmin']);

        // -- Operations Central Hub (Materials, Holidays, Working Hours) --
        $routes->get('operations/config',                   'OperationsHubController::getConfig');
        $routes->get('operations/materials',                'OperationsHubController::getMaterials');
        $routes->post('operations/materials',               'OperationsHubController::createMaterial',     ['filter' => 'role:admin,staff,director,superadmin']);
        $routes->patch('operations/materials/(:num)/adjust-quantity', 'OperationsHubController::adjustMaterialQuantity/$1', ['filter' => 'role:admin,staff,director,superadmin']);
        $routes->patch('operations/materials/(:num)',       'OperationsHubController::updateMaterial/$1',  ['filter' => 'role:admin,staff,director,superadmin']);
        $routes->delete('operations/materials/(:num)',      'OperationsHubController::deleteMaterial/$1',  ['filter' => 'role:admin,staff,director,superadmin']);
        $routes->post('operations/materials/seed-defaults', 'OperationsHubController::seedDefaults',       ['filter' => 'role:admin,staff,director,superadmin']);
        $routes->get('operations/holidays',                 'OperationsHubController::getHolidays');
        $routes->post('operations/holidays',                'OperationsHubController::createHoliday',      ['filter' => 'role:director,superadmin']);
        $routes->patch('operations/holidays/(:num)',        'OperationsHubController::updateHoliday/$1',   ['filter' => 'role:director,superadmin']);
        $routes->delete('operations/holidays/(:num)',       'OperationsHubController::deleteHoliday/$1',   ['filter' => 'role:director,superadmin']);
        $routes->get('operations/working-hours',            'OperationsHubController::getWorkingHours');
        $routes->post('operations/working-hours',           'OperationsHubController::updateWorkingHours', ['filter' => 'role:director,superadmin']);

        // -- Superadmin (Master Administration, User Lifecycle & Verification) --
        $routes->get('superadmin/stats',                  'SuperadminController::stats',          ['filter' => 'role:superadmin']);
        $routes->get('superadmin/users',                  'SuperadminController::users',          ['filter' => 'role:superadmin']);
        $routes->post('superadmin/users',                 'SuperadminController::createUser',     ['filter' => 'role:superadmin']);
        $routes->get('superadmin/users/inactive-summary', 'SuperadminController::inactiveSummary', ['filter' => 'role:superadmin']);
        $routes->post('superadmin/users/archive-inactive','SuperadminController::archiveInactiveUsers', ['filter' => 'role:superadmin']);
        $routes->get('superadmin/users/(:segment)',       'SuperadminController::showUser/$1',    ['filter' => 'role:superadmin']);
        $routes->put('superadmin/users/(:segment)',       'SuperadminController::updateUser/$1',  ['filter' => 'role:superadmin']);
        $routes->delete('superadmin/users/(:segment)',    'SuperadminController::deleteUser/$1',  ['filter' => 'role:superadmin']);
        $routes->match(['patch', 'post'], 'superadmin/users/(:segment)/verify', 'SuperadminController::verifyUser/$1', ['filter' => 'role:superadmin']);
        $routes->match(['patch', 'post'], 'superadmin/users/(:segment)/reject', 'SuperadminController::rejectVerification/$1', ['filter' => 'role:superadmin']);
        $routes->match(['patch', 'post', 'put'], 'superadmin/users/(:segment)/status', 'SuperadminController::updateStatus/$1', ['filter' => 'role:superadmin']);
        $routes->post('superadmin/users/(:segment)/unlock', 'SuperadminController::unlockUser/$1', ['filter' => 'role:superadmin']);
        $routes->get('superadmin/audit-logs',             'SuperadminController::auditLogs',      ['filter' => 'role:superadmin']);
        $routes->post('superadmin/audit-logs/log-access', 'SuperadminController::logAuditAccess', ['filter' => 'role:superadmin']);
        $routes->get('superadmin/account-activity-logs',  'SuperadminController::accountActivityLogs', ['filter' => 'role:superadmin']);

        // -- Emergency Maintenance Mode (Superadmin) --
        $routes->get('superadmin/maintenance',            'SuperadminController::getMaintenanceStatus',    ['filter' => 'role:superadmin']);
        $routes->post('superadmin/maintenance',           'SuperadminController::updateMaintenanceStatus', ['filter' => 'role:superadmin']);

        // -- System Backup & Disaster Recovery (Superadmin) --
        $routes->get('superadmin/backups',                     'BackupController::index',                    ['filter' => 'role:superadmin']);
        $routes->post('superadmin/backups',                    'BackupController::create',                   ['filter' => 'role:superadmin']);
        $routes->post('superadmin/backups/(:num)/restore',     'BackupController::restore/$1',               ['filter' => 'role:superadmin']);
        $routes->post('superadmin/backups/restore-latest',     'BackupController::restoreLatest',            ['filter' => 'role:superadmin']);
        $routes->post('superadmin/backups/restore-upload',      'BackupController::restoreUpload',            ['filter' => 'role:superadmin']);
        $routes->get('superadmin/backups/(:num)/download',     'BackupController::download/$1',              ['filter' => 'role:superadmin']);
        $routes->post('superadmin/backups/(:num)/sync-gdrive', 'BackupController::syncGoogleDrive/$1',        ['filter' => 'role:superadmin']);
        $routes->delete('superadmin/backups/(:num)',           'BackupController::delete/$1',                 ['filter' => 'role:superadmin']);
        $routes->get('superadmin/backups/schedule',            'BackupController::getSchedule',              ['filter' => 'role:superadmin']);
        $routes->post('superadmin/backups/schedule',           'BackupController::updateSchedule',           ['filter' => 'role:superadmin']);
        $routes->post('superadmin/backups/auto-run',           'BackupController::runAutoBackup',            ['filter' => 'role:superadmin']);
        $routes->post('superadmin/backups/seed-snapshots',      'BackupController::seedSnapshots',            ['filter' => 'role:superadmin']);
        $routes->get('superadmin/backups/gdrive-status',        'BackupController::getGoogleDriveStatus',     ['filter' => 'role:superadmin']);
        $routes->post('superadmin/backups/gdrive-config',       'BackupController::updateGoogleDriveConfig',  ['filter' => 'role:superadmin']);
        $routes->post('superadmin/backups/gdrive-oauth-url',    'BackupController::getGoogleOAuthUrl',        ['filter' => 'role:superadmin']);
        $routes->get('superadmin/backups/google-oauth-callback','BackupController::googleOAuthCallback',      ['filter' => 'role:superadmin']);

        // -- System Settings & Resend.com Email Integration (Superadmin) --
        $routes->get('settings/resend',        'SystemSettingController::getResendConfig',    ['filter' => 'role:superadmin']);
        $routes->post('settings/resend',       'SystemSettingController::updateResendConfig', ['filter' => 'role:superadmin']);
        $routes->post('settings/resend-key',   'SystemSettingController::updateResendConfig', ['filter' => 'role:superadmin']);
        $routes->post('settings/resend/test',  'SystemSettingController::testResendEmail',    ['filter' => 'role:superadmin']);

        // -- Notifications --
        $routes->get('notifications',             'NotificationController::index');
        $routes->post('notifications/read/(:num)','NotificationController::markAsRead/$1');
        $routes->post('notifications/read-all',   'NotificationController::markAllAsRead');
        $routes->delete('notifications/clear',    'NotificationController::clearRead');
    });
});

// Default welcome route (remove or redirect in production)
$routes->get('/', 'Home::index');