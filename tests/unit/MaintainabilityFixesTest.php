<?php

declare(strict_types=1);

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;

final class MaintainabilityFixesTest extends CIUnitTestCase
{
    public function testTicketActionControllerUsesTicketEnrichmentTrait(): void
    {
        $ref    = new \ReflectionClass(\App\Controllers\API\TicketActionController::class);
        $traits = $ref->getTraitNames();

        $this->assertContains(\App\Controllers\API\Concerns\TicketEnrichmentTrait::class, $traits);
        $this->assertTrue($ref->hasMethod('enrichTickets'));
        $this->assertTrue($ref->hasMethod('releaseWorkersAfterTicketClosure'));
    }

    public function testSessionConfigResolvesValidFileHandler(): void
    {
        $sessionConfig = new \Config\Session();

        $this->assertSame(\CodeIgniter\Session\Handlers\FileHandler::class, $sessionConfig->driver);
        $this->assertTrue(class_exists($sessionConfig->driver));
    }

    public function testAuthControllerHasNoBrokenProxyMethods(): void
    {
        $ref = new \ReflectionClass(\App\Controllers\API\AuthController::class);

        $removed = [
            'getDelegationUnits',
            'assumeUnitHead',
            'revertUnitHead',
            'updateProfile',
            'changePassword',
            'uploadAvatar',
            'getAvatar',
            'uploadSignature',
            'deleteSignature',
            'getSignature',
            'getDocumentSignatures',
            'getIdCard',
            'getIdSelfie',
            'forgotPassword',
            'verifyResetToken',
            'resetPassword',
        ];

        foreach ($removed as $method) {
            $this->assertFalse($ref->hasMethod($method), "AuthController should not define dead proxy {$method}().");
        }

        $this->assertTrue($ref->hasMethod('maintenanceStatus'));
    }

    public function testAuthControllerDoesNotReferenceDynamicJwtPayloadProperty(): void
    {
        $src = file_get_contents(APPPATH . 'Controllers/API/AuthController.php');
        $this->assertStringNotContainsString('$this->request->jwtPayload', $src);
    }

    public function testDirectorDelegationPreservesSuperadminRole(): void
    {
        $src = file_get_contents(APPPATH . 'Controllers/API/DirectorDelegationController.php');
        $this->assertStringNotContainsString("'original_role'    => 'director'", $src);
        $this->assertStringContainsString("'/superadmin/dashboard'", $src);
        $this->assertStringContainsString('destroyUserSession', $src);
    }

    public function testTicketModelHasNoUndefinedWhereUnitForToday(): void
    {
        $src = file_get_contents(APPPATH . 'Models/TicketModel.php');
        $this->assertStringNotContainsString('$whereUnitForToday', $src);
        $this->assertStringContainsString('AVG(NULLIF(courtesy_rating, 0))', $src);
        $this->assertStringContainsString('GET_LOCK(?, 10)', $src);
    }

    public function testPersonnelControllerFixesUndefinedEmailAndReassignedReason(): void
    {
        $src = file_get_contents(APPPATH . 'Controllers/API/PersonnelController.php');
        $this->assertStringNotContainsString("'email'        => \$email", $src);
        $this->assertStringNotContainsString("'reassignment_reason'", $src);
        $this->assertStringContainsString("'reassigned_reason'", $src);
    }

    public function testBorrowingControllerSkipsStockRestoreForLostAndDamaged(): void
    {
        $src = file_get_contents(APPPATH . 'Controllers/API/BorrowingController.php');
        $this->assertStringContainsString("\$restorableConditions = ['excellent', 'good', 'fair'];", $src);
        $this->assertStringContainsString('FOR UPDATE', $src);
        $this->assertStringContainsString('LEAST(quantity_total, quantity_available + ?)', $src);
    }

    public function testTicketFeedbackModelUsesAvgTimelinessAlias(): void
    {
        $src = file_get_contents(APPPATH . 'Models/TicketFeedbackModel.php');
        $this->assertStringNotContainsString("timeliness_rating'] ??", $src);
    }

    public function testBaseControllerProvidesIsWorkerAssignedToTicket(): void
    {
        $ref = new \ReflectionClass(\App\Controllers\BaseController::class);
        $this->assertTrue($ref->hasMethod('isWorkerAssignedToTicket'));
    }

    public function testInventoryControllerLogsToAccountActivityLogNotTicketLogs(): void
    {
        $src = file_get_contents(APPPATH . 'Controllers/API/InventoryController.php');
        $this->assertStringNotContainsString("'inventory-' . \$id", $src);
        $this->assertStringContainsString('AccountActivityLogModel', $src);
    }
}
