<?php

namespace App\Controllers;

use App\Libraries\RequestContext;
use CodeIgniter\Controller;
use CodeIgniter\API\ResponseTrait;
use CodeIgniter\HTTP\CLIRequest;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * BaseController
 *
 * Provides common functionality for all API controllers:
 * - Standardised JSON response methods
 * - Input sanitization
 * - Current-user accessor (populated by JwtAuthFilter)
 *
 * All controllers extend this class instead of CodeIgniter's Controller
 * so they inherit these capabilities automatically.
 */
abstract class BaseController extends Controller
{
    use ResponseTrait;

    /** @var IncomingRequest */
    protected $request;

    /**
     * Helpers auto-loaded for every request handled by child controllers.
     * @var list<string>
     */
    protected $helpers = ['sanitize', 'url', 'text'];

    public function initController(RequestInterface $request, ResponseInterface $response, LoggerInterface $logger): void
    {
        parent::initController($request, $response, $logger);
        helper('sanitize');

        try {
            $db = \Config\Database::connect();
            $db->query("SET time_zone = '+08:00'");
        } catch (\Throwable $e) {
            // Non-blocking fallback if connection cannot set timezone immediately
        }
    }

    // -------------------------------------------------------------------------
    // Standardised Response Helpers
    // -------------------------------------------------------------------------

    /**
     * Return a 200 OK JSON success response.
     */
    protected function successResponse(string $message, array $data = [], int $httpCode = ResponseInterface::HTTP_OK): ResponseInterface
    {
        return $this->response->setStatusCode($httpCode)->setJSON([
            'status'  => true,
            'message' => $message,
            'data'    => $data,
        ]);
    }

    /**
     * Return a JSON error response.
     */
    protected function errorResponse(string $message, array $errors = [], int $httpCode = ResponseInterface::HTTP_BAD_REQUEST, array $data = []): ResponseInterface
    {
        $payload = [
            'status'  => false,
            'message' => $message,
            'errors'  => $errors,
        ];

        if (!empty($data)) {
            $payload['data'] = $data;
        } elseif (!empty($errors) && !isset($errors[0])) {
            $payload['data'] = $errors;
        }

        return $this->response->setStatusCode($httpCode)->setJSON($payload);
    }

    /**
     * Return a 404 Not Found response.
     */
    protected function notFoundResponse(string $resource = 'Resource'): ResponseInterface
    {
        return $this->errorResponse("{$resource} not found.", [], ResponseInterface::HTTP_NOT_FOUND);
    }

    /**
     * Return a 403 Forbidden response.
     */
    protected function forbiddenResponse(string $message = 'You do not have permission to perform this action.'): ResponseInterface
    {
        return $this->errorResponse($message, [], ResponseInterface::HTTP_FORBIDDEN);
    }

    // -------------------------------------------------------------------------
    // Current User Accessor (set by JwtAuthFilter)
    // -------------------------------------------------------------------------

    /**
     * Get the full JWT payload of the currently authenticated user.
     * Populated by JwtAuthFilter via the RequestContext static registry.
     */
    protected function currentUser(): array
    {
        return RequestContext::getJwtPayload();
    }

    /**
     * Get a specific field from the JWT payload.
     */
    protected function currentUserId(): ?string
    {
        return $this->currentUser()['id'] ?? null;
    }

    protected function currentUserRole(): ?string
    {
        return $this->currentUser()['role'] ?? null;
    }

    protected function currentUserUnitId(): ?int
    {
        $unitId = $this->currentUser()['unit_id'] ?? null;
        return $unitId !== null ? (int) $unitId : null;
    }

    /**
     * Check whether the current user is a staff/operational role.
     * Staff are internal GSO sub-unit personnel (provisioned by Superadmin IT).
     */
    protected function isStaffRole(): bool
    {
        return in_array($this->currentUserRole(), ['admin', 'staff', 'director', 'superadmin'], true);
    }

    /**
     * Determine whether session cookies must carry the Secure flag.
     * Accounts for SSL-terminating proxies and production environment settings.
     */
    protected function isSecureRequest(): bool
    {
        if ($this->request->isSecure()) {
            return true;
        }
        if (defined('ENVIRONMENT') && ENVIRONMENT === 'production') {
            return true;
        }
        $forwardedProto = strtolower($this->request->getHeaderLine('X-Forwarded-Proto'));
        if ($forwardedProto === 'https') {
            return true;
        }
        $baseUrl = strtolower((string) env('app.baseURL', ''));
        return str_starts_with($baseUrl, 'https://');
    }

    /**
     * Map of unit code strings to internal numeric IDs.
     */
    protected const GLOBAL_UNIT_MAP = [
        'FGMU' => 1,
        'LEAU' => 2,
        'SSU'  => 3,
    ];

    /**
     * Resolve a unit code or integer to a validated unit ID.
     */
    protected function resolveUnitId(int|string $unit): ?int
    {
        if (is_numeric($unit)) {
            return (int) $unit;
        }
        return self::GLOBAL_UNIT_MAP[strtoupper(trim((string) $unit))] ?? null;
    }

    /**
     * Enforces tenant/unit scoping.
     * Directors have university-wide jurisdiction.
     * Admins and Staff are scoped strictly to their assigned unit_id.
     *
     * @param int|string $targetUnit Unit ID or Unit Code (e.g. 'FGMU', 1)
     * @param string $customMessage Optional custom error message
     * @return ResponseInterface|null Returns a 403 response if forbidden, or null if allowed.
     */
    protected function assertUnitAccess(int|string $targetUnit, string $customMessage = ''): ?ResponseInterface
    {
        $targetUnitId = $this->resolveUnitId($targetUnit);
        if ($targetUnitId === null) {
            return $this->errorResponse("Invalid unit specification: {$targetUnit}.", [], ResponseInterface::HTTP_BAD_REQUEST);
        }

        $userRole   = $this->currentUserRole();
        $userUnitId = $this->currentUserUnitId();

        // Directors have campus-wide oversight
        if (in_array($userRole, ['director', 'superadmin'], true)) {
            return null;
        }

        // Unit Admins and Staff must match their assigned unit_id
        if (in_array($userRole, ['admin', 'staff'], true)) {
            if ($userUnitId === null || $userUnitId !== $targetUnitId) {
                $msg = !empty($customMessage) 
                    ? $customMessage 
                    : "Jurisdiction error: Your account is scoped to unit #{$userUnitId}, cannot manage unit #{$targetUnitId}.";
                return $this->forbiddenResponse($msg);
            }
            return null;
        }

        // Other roles (e.g. student, employee) do not have unit management access
        return $this->forbiddenResponse('You do not have permission to manage this unit.');
    }

    /**
     * Checks if current user has operational access to a ticket,
     * either as the primary unit admin, campus-wide authority, or an accepted collaborator.
     */
    protected function assertTicketAccess(array|string $ticketOrId): ?ResponseInterface
    {
        $userRole = $this->currentUserRole();
        if (in_array($userRole, ['director', 'superadmin'], true)) {
            return null;
        }

        $ticket = is_array($ticketOrId) ? $ticketOrId : (new \App\Models\TicketModel())->find($ticketOrId);
        if (!$ticket) {
            return $this->notFoundResponse('Ticket');
        }

        $userUnitId = $this->currentUserUnitId();
        if ($userUnitId && (int)$ticket['unit_id'] === $userUnitId) {
            return null;
        }

        // Check if user's unit is an active or pending collaborating unit
        $collabModel = new \App\Models\TicketCollaborationModel();
        if ($userUnitId && $collabModel->isUnitCollaborating($ticket['id'], $userUnitId)) {
            return null;
        }

        return $this->forbiddenResponse("Jurisdiction error: Your unit (#{$userUnitId}) does not have access to ticket #{$ticket['id']}.");
    }

    /**
     * Check whether a worker user is assigned to the specified ticket.
     */
    protected function isWorkerAssignedToTicket(string $ticketId, string $userId): bool
    {
        if ($userId === '' || $ticketId === '') {
            return false;
        }

        $db  = \Config\Database::connect();
        $row = $db->table('ticket_assignments ta')
            ->select('ta.id')
            ->join('personnel p', 'p.id = ta.personnel_id', 'left')
            ->where('ta.ticket_id', $ticketId)
            ->groupStart()
                ->where('p.user_id', $userId)
                ->orWhere('ta.personnel_id', $userId)
            ->groupEnd()
            ->get(1)
            ->getRowArray();

        return !empty($row);
    }

    /**
     * Asserts that the authenticated user has the specified capability according to the dynamic RBAC matrix.
     */
    protected function assertPermission(string $featureKey, string $customMessage = ''): ?ResponseInterface
    {
        $role = $this->currentUserRole();
        if (!$role) {
            return $this->forbiddenResponse('Unauthenticated.');
        }
        if ($role === 'superadmin') {
            return null;
        }

        $permissionModel = new \App\Models\RolePermissionModel();
        if (!$permissionModel->hasPermission($role, $featureKey)) {
            $msg = !empty($customMessage) 
                ? $customMessage 
                : "Access Denied: Your role ({$role}) does not have permission for '{$featureKey}'.";
            return $this->forbiddenResponse($msg);
        }

        return null;
    }
}

