<?php

namespace App\Models;

use CodeIgniter\Model;

/**
 * PersonnelModel
 *
 * Represents field workers (FGMU: plumbers, electricians, etc.),
 * and LEAU groundskeepers/gardeners.
 */
class PersonnelModel extends Model
{
    protected $table         = 'personnel';
    protected $primaryKey    = 'id';
    protected $useAutoIncrement = false; // UUID primary key
    protected $returnType    = 'array';
    protected $useTimestamps = true;
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';
    protected $allowedFields = [
        'id',
        'user_id',
        'unit_id',
        'name',
        'specialty',
        'status',
        'updated_at',
    ];

    protected $validationRules = [];

    /**
     * Get all personnel for a given unit, with their current active assignment.
     */
    public function getByUnit(int $unitId): array
    {
        $db = \Config\Database::connect();

        $personnel = $this->where('unit_id', $unitId)
                          ->orderBy('specialty', 'ASC')
                          ->orderBy('name', 'ASC')
                          ->findAll();

        if (empty($personnel)) {
            return [];
        }

        // Auto-heal unlinked personnel records in a single bulk query if any lack user_id
        $hasUnlinked = false;
        foreach ($personnel as $pCheck) {
            if (empty($pCheck['user_id']) && trim((string) ($pCheck['name'] ?? '')) !== '') {
                $hasUnlinked = true;
                break;
            }
        }

        if ($hasUnlinked) {
            try {
                $candidateUsers = $db->table('users')
                    ->select('id, first_name, last_name')
                    ->whereIn('role', ['worker', 'personnel', 'staff'])
                    ->groupStart()
                        ->where('unit_id', $unitId)
                        ->orWhere('unit_id IS NULL', null, false)
                    ->groupEnd()
                    ->get()
                    ->getResultArray();

                $nameMap = [];
                foreach ($candidateUsers as $cu) {
                    $spaced = strtolower(trim(($cu['first_name'] ?? '') . ' ' . ($cu['last_name'] ?? '')));
                    $compact = str_replace(' ', '', $spaced);
                    if ($spaced !== '' && !isset($nameMap[$spaced])) {
                        $nameMap[$spaced] = $cu['id'];
                    }
                    if ($compact !== '' && !isset($nameMap[$compact])) {
                        $nameMap[$compact] = $cu['id'];
                    }
                }

                $batchUpdates = [];
                $now = date('Y-m-d H:i:s');
                foreach ($personnel as &$p) {
                    if (!empty($p['user_id'])) {
                        continue;
                    }
                    $pName = trim((string) ($p['name'] ?? ''));
                    if ($pName === '') {
                        continue;
                    }
                    $lowerName = strtolower($pName);
                    $compactName = str_replace(' ', '', $lowerName);
                    $matchedUserId = $nameMap[$lowerName] ?? $nameMap[$compactName] ?? null;
                    if ($matchedUserId) {
                        $p['user_id'] = $matchedUserId;
                        $batchUpdates[] = [
                            'id'         => $p['id'],
                            'user_id'    => $matchedUserId,
                            'updated_at' => $now,
                        ];
                    }
                }
                unset($p);

                if (!empty($batchUpdates)) {
                    $db->table('personnel')->updateBatch($batchUpdates, 'id');
                }
            } catch (\Throwable $ignored) {
            }
        }

        $personnelIds = array_column($personnel, 'id');
        $userIds = array_values(array_filter(array_column($personnel, 'user_id')));
        
        $userMap = [];
        if (!empty($userIds)) {
            $users = $db->table('users')
                ->select('id, email, contact_number, status as user_status')
                ->whereIn('id', $userIds)
                ->get()->getResultArray();
            foreach ($users as $u) {
                $userMap[$u['id']] = $u;
            }
        }

        $assignments = $db->table('ticket_assignments ta')
            ->select('ta.*, t.service_type, t.is_project, t.project_title, t.status as ticket_status, t.target_completion_date')
            ->join('tickets t', 't.id = ta.ticket_id', 'left')
            ->whereIn('ta.personnel_id', $personnelIds)
            ->where('ta.completed_at IS NULL')
            ->orderBy('ta.is_emergency', 'DESC')
            ->orderBy('ta.queue_order', 'ASC')
            ->orderBy('ta.assigned_at', 'ASC')
            ->get()->getResultArray();

        $assignmentMap = [];
        foreach ($assignments as $a) {
            $assignmentMap[$a['personnel_id']][] = $a;
        }

        // Query team stats for all active tickets across these workers
        $ticketIds = array_values(array_unique(array_filter(array_column($assignments, 'ticket_id'))));
        $ticketTeamStats = [];
        if (!empty($ticketIds)) {
            $allTeamRows = $db->table('ticket_assignments ta')
                ->select('ta.ticket_id, ta.personnel_id, p.name as worker_name, p.status as worker_status')
                ->join('personnel p', 'p.id = ta.personnel_id', 'left')
                ->whereIn('ta.ticket_id', $ticketIds)
                ->where('ta.completed_at IS NULL')
                ->get()->getResultArray();

            foreach ($allTeamRows as $r) {
                $tId = $r['ticket_id'];
                if (!isset($ticketTeamStats[$tId])) {
                    $ticketTeamStats[$tId] = [
                        'total_workers' => 0,
                        'workers'       => [],
                        'on_leave_count'=> 0,
                    ];
                }
                $ticketTeamStats[$tId]['total_workers']++;
                $ticketTeamStats[$tId]['workers'][] = [
                    'id'     => $r['personnel_id'],
                    'name'   => $r['worker_name'],
                    'status' => $r['worker_status'],
                ];
                if (in_array($r['worker_status'], ['on_leave', 'On Leave'], true)) {
                    $ticketTeamStats[$tId]['on_leave_count']++;
                }
            }
        }

        foreach ($personnel as &$p) {
            $rawAssignments = $assignmentMap[$p['id']] ?? [];
            $formattedAssignments = [];
            foreach ($rawAssignments as $idx => $a) {
                $taskName = !empty($a['is_project'])
                    ? ($a['project_title'] ?: 'Office Project')
                    : (!empty($a['service_type']) ? $a['service_type'] : ($a['task_notes'] ?? 'Assigned Work'));

                $teamInfo = $ticketTeamStats[$a['ticket_id']] ?? null;
                $totalTeam = $teamInfo['total_workers'] ?? 1;
                $isSolo = ($totalTeam <= 1);
                $otherMembers = [];
                if ($teamInfo) {
                    foreach ($teamInfo['workers'] as $w) {
                        if ((string)$w['id'] !== (string)$p['id'] && !empty($w['name'])) {
                            $otherMembers[] = $w['name'];
                        }
                    }
                }

                $formattedAssignments[] = [
                    'id'                     => $a['id'],
                    'ticket_id'              => $a['ticket_id'],
                    'service_type'           => $a['service_type'] ?? null,
                    'is_project'             => (int) ($a['is_project'] ?? 0),
                    'project_title'          => $a['project_title'] ?? null,
                    'task'                   => $taskName,
                    'implementation_date'    => $a['implementation_date'] ?? null,
                    'ticket_status'          => $a['ticket_status'] ?? null,
                    'is_emergency'           => (int) ($a['is_emergency'] ?? 0),
                    'queue_order'            => (int) ($a['queue_order'] ?? ($idx + 1)),
                    'status'                 => $a['status'] ?? 'active',
                    'target_completion_date' => $a['target_completion_date'] ?? null,
                    'is_solo'                => $isSolo,
                    'team_size'              => $totalTeam,
                    'other_team_members'     => $otherMembers,
                    'on_leave_team_count'    => $teamInfo['on_leave_count'] ?? 0,
                ];
            }

            $p['assignments']      = $formattedAssignments;
            $p['assignment_count'] = count($formattedAssignments);

            // Portal device account linkage metadata
            $p['has_account']  = !empty($p['user_id']);
            $p['user_email']   = $userMap[$p['user_id']]['email'] ?? null;
            $p['user_contact'] = $userMap[$p['user_id']]['contact_number'] ?? null;

            // Backward compatibility fields for current/next slots
            $p['assigned_ticket_id'] = $formattedAssignments[0]['ticket_id'] ?? null;
            $p['is_project']         = $formattedAssignments[0]['is_project'] ?? 0;
            $p['project_title']      = $formattedAssignments[0]['project_title'] ?? null;
            $p['ticket_task']        = $formattedAssignments[0]['task'] ?? null;
            $p['implementation_date'] = $formattedAssignments[0]['implementation_date'] ?? null;
            $p['ticket_status']       = $formattedAssignments[0]['ticket_status'] ?? null;
            $p['service_type']        = $formattedAssignments[0]['service_type'] ?? null;
            $p['is_emergency']        = $formattedAssignments[0]['is_emergency'] ?? 0;
            $p['is_solo_job']         = $formattedAssignments[0]['is_solo'] ?? true;
            $p['team_size']           = $formattedAssignments[0]['team_size'] ?? 1;
            $p['other_team_members']  = $formattedAssignments[0]['other_team_members'] ?? [];
            $p['on_leave_team_count'] = $formattedAssignments[0]['on_leave_team_count'] ?? 0;

            $p['next_assignment_id'] = $formattedAssignments[1]['ticket_id'] ?? null;
            $p['next_is_project']    = $formattedAssignments[1]['is_project'] ?? 0;
            $p['next_ticket_task']   = $formattedAssignments[1]['task'] ?? null;
            $p['next_implementation_date'] = $formattedAssignments[1]['implementation_date'] ?? null;

            // Full backlog beyond first active job
            $p['backlog'] = array_slice($formattedAssignments, 1);
        }
        unset($p);

        return $personnel;
    }

    /**
     * Find personnel record linked to a given user ID.
     */
    public function findByUserId(string $userId): ?array
    {
        return $this->where('user_id', $userId)->first();
    }

    /**
     * Get all available workers in a unit (for admin assignment dropdowns).
     * Excludes only staff who are currently on leave or inactive/retired.
     */
    public function getAvailableByUnit(int $unitId): array
    {
        return $this->where('unit_id', $unitId)
                    ->whereNotIn('status', ['on_leave', 'inactive', 'retired'])
                    ->orderBy('specialty', 'ASC')
                    ->findAll();
    }
}
