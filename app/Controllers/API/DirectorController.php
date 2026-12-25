<?php

namespace App\Controllers\API;

use App\Controllers\BaseController;
use App\Models\TicketModel;
use App\Models\TicketFeedbackModel;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Database;

/**
 * DirectorController
 *
 * Executive dashboard with aggregated analytics for all sub-units.
 *
 * Endpoints:
 *  GET /api/v1/director/analytics          - System-wide KPI summary
 *  GET /api/v1/director/analytics/:unit    - Per-unit analytics
 */
class DirectorController extends BaseController
{
    private TicketModel $ticketModel;
    private TicketFeedbackModel $feedbackModel;

    private const UNIT_MAP = ['FGMU' => 1, 'LEAU' => 2, 'SSU' => 3];

    public function __construct()
    {
        $this->ticketModel   = new TicketModel();
        $this->feedbackModel = new TicketFeedbackModel();
    }

    /**
     * Get system-wide analytics for all units with periodic drilldown (monthly, quarterly, annual, all-time).
     * Returns consolidated KPIs, unit performance comparison matrix, service distributions, and feedback ratings.
     */
    public function analytics(): ResponseInterface
    {
        $db = Database::connect();

        // 1. Period & Timeframe Filters
        $period = strtolower((string)($this->request->getGet('period') ?? 'all'));
        if (!in_array($period, ['all', 'year', 'quarter', 'month', 'day', 'daily'])) {
            $period = 'all';
        }
        if ($period === 'daily') {
            $period = 'day';
        }

        $currentYear = (int)date('Y');
        $currentMonth = (int)date('n');
        $currentQuarter = (int)ceil($currentMonth / 3);

        $yearRaw = $this->request->getGet('year');
        $year = ($yearRaw !== null && is_numeric($yearRaw)) ? (int)$yearRaw : $currentYear;

        $quarterRaw = $this->request->getGet('quarter');
        $quarter = ($quarterRaw !== null && is_numeric($quarterRaw)) ? (int)$quarterRaw : $currentQuarter;

        $monthRaw = $this->request->getGet('month');
        $month = ($monthRaw !== null && is_numeric($monthRaw)) ? (int)$monthRaw : $currentMonth;

        $dateRaw = $this->request->getGet('date');
        $targetDate = ($dateRaw && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateRaw)) ? $dateRaw : date('Y-m-d');

        $unitFilter = strtoupper((string)($this->request->getGet('unit') ?? 'ALL'));
        $includeMatItemsRaw = $this->request->getGet('include_material_items');
        $includeMaterialItems = ($includeMatItemsRaw === null || $includeMatItemsRaw === '' || !in_array(strtolower((string) $includeMatItemsRaw), ['0', 'false', 'no'], true));

        $periodBounds = \App\Libraries\DateRangeHelper::buildPeriodBounds($period, $year, $quarter, $month, $targetDate);

        // Short-TTL response cache keyed by all query filters
        $cacheKey = 'director_analytics_' . md5(json_encode([
            $period, $year, $quarter, $month, $targetDate, $unitFilter, $includeMaterialItems ? 1 : 0,
        ]));
        try {
            $cachedPayload = cache()->get($cacheKey);
            if (is_array($cachedPayload) && isset($cachedPayload['summary'], $cachedPayload['units'])) {
                return $this->successResponse('Executive analytics retrieved.', $cachedPayload);
            }
        } catch (\Throwable $e) {
            // Fall through to DB
        }

        $filters = [
            'period'  => $period,
            'year'    => $year,
            'quarter' => $quarter,
            'month'   => $month,
            'date'    => $targetDate,
        ];

        // Format human-friendly period label and document report title
        $monthNames = [
            1 => 'January', 2 => 'February', 3 => 'March', 4 => 'April',
            5 => 'May', 6 => 'June', 7 => 'July', 8 => 'August',
            9 => 'September', 10 => 'October', 11 => 'November', 12 => 'December'
        ];
        $quarterLabels = [
            1 => 'Q1 (Jan - Mar)', 2 => 'Q2 (Apr - Jun)',
            3 => 'Q3 (Jul - Sep)', 4 => 'Q4 (Oct - Dec)'
        ];

        if ($period === 'day') {
            $isToday = ($targetDate === date('Y-m-d'));
            $periodLabel = $isToday ? "Today (" . date('M j, Y') . ")" : date('F j, Y', strtotime($targetDate));
            $reportTitle = "Daily Operations & Performance Report";
            $reportType = "Daily";
        } elseif ($period === 'month') {
            $periodLabel = ($monthNames[$month] ?? "Month {$month}") . " {$year}";
            $reportTitle = "Monthly Performance & Operations Report";
            $reportType = "Monthly";
        } elseif ($period === 'quarter') {
            $periodLabel = ($quarterLabels[$quarter] ?? "Q{$quarter}") . " {$year}";
            $reportTitle = "Quarterly Performance & Operations Report";
            $reportType = "Quarterly";
        } elseif ($period === 'year') {
            $periodLabel = "Calendar Year {$year}";
            $reportTitle = "Annual Performance & Operations Report";
            $reportType = "Annual";
        } else {
            $periodLabel = "All-Time";
            $reportTitle = "Comprehensive Operations & Performance Report";
            $reportType = "All-Time";
        }

        // Available historical years from tickets table
        $yearsResult = $db->query("SELECT DISTINCT YEAR(submitted_at) AS yr FROM tickets WHERE submitted_at IS NOT NULL ORDER BY yr DESC")->getResultArray();
        $availableYears = array_values(array_filter(array_map(fn($r) => (int)$r['yr'], $yearsResult)));
        if (!in_array($currentYear, $availableYears)) {
            array_unshift($availableYears, $currentYear);
        }

        // Unit names map
        $unitFullNames = [
            'FGMU' => 'Facilities & Grounds Management Unit',
            'LEAU' => 'Landscaping & Environmental Aesthetics Unit',
            'SSU'  => 'Safety & Security Services Unit'
        ];

        // 2. Compute Per-Unit Statistics
        $units = [];
        $totalRequestsAcross = 0;
        $totalResolvedAcross = 0;
        $totalDeclinedAcross = 0;
        $totalPendingAcross  = 0;
        $totalProcessingAcross = 0;
        $totalScheduledAcross = 0;
        $totalActiveWorkingAcross = 0;

        foreach (self::UNIT_MAP as $code => $id) {
            $stats   = $this->ticketModel->getStatsByUnit($id, $filters);
            $ratings = $this->feedbackModel->getUnitAverageRatings($id, $filters);

            $uTotal    = (int)($stats['total'] ?? 0);
            $uResolved = (int)($stats['resolved'] ?? 0);
            $uDeclined = (int)($stats['declined'] ?? 0);
            $uPending  = (int)($stats['pending'] ?? 0);
            $uProcessing = (int)($stats['processing'] ?? 0);
            $uScheduled = (int)($stats['scheduled'] ?? 0);
            $uActiveWorking = (int)($stats['active_working'] ?? 0);

            $eligible = max(1, $uTotal - $uDeclined);
            $compRate = $uTotal > 0 ? round(($uResolved / $eligible) * 100, 1) : 0;

            $units[$code] = [
                'unit'             => $code,
                'name'             => $unitFullNames[$code] ?? $code,
                'stats'            => $stats,
                'completion_rate'  => min(100, $compRate),
                'avg_ratings'      => $ratings,
                'unresolved'       => max(0, $uTotal - ($uResolved + $uDeclined)),
                'total'            => $uTotal,
                'resolved'         => $uResolved,
                'declined'         => $uDeclined,
                'pending'          => $uPending,
                'processing'       => $uProcessing,
                'scheduled'        => $uScheduled,
                'active_working'   => $uActiveWorking,
            ];

            $totalRequestsAcross += $uTotal;
            $totalResolvedAcross += $uResolved;
            $totalDeclinedAcross += $uDeclined;
            $totalPendingAcross  += $uPending;
            $totalProcessingAcross += $uProcessing;
            $totalScheduledAcross += $uScheduled;
            $totalActiveWorkingAcross += $uActiveWorking;
        }

        // Overall completion rate
        $overallEligible = max(1, $totalRequestsAcross - $totalDeclinedAcross);
        $overallCompletionRate = $totalRequestsAcross > 0 ? round(($totalResolvedAcross / $overallEligible) * 100, 1) : 0;

        // Overall campus-wide feedback ratings for the period
        $overallRatings = $this->feedbackModel->getUnitAverageRatings(null, $filters);

        // 3. Service Categories Breakdown for the Period (Overall & Per Sub-Unit)
        $dateConds = [];
        $dateParams = [];
        if ($periodBounds !== null) {
            $dateConds[] = \App\Libraries\DateRangeHelper::singleColumnRange('t.submitted_at', $periodBounds, $dateParams);
        }
        $whereSql = !empty($dateConds) ? "WHERE " . implode(" AND ", $dateConds) : "";

        // A ticket may bundle multiple services from the same unit
        // (stored as a comma-separated service_type, e.g. "Carpentry, Electrical").
        // Group in SQL first so we only transfer distinct (unit, service_type) combos.
        $ticketServiceRows = $db->query("
            SELECT
                u.code AS unit_code,
                u.name AS unit_name,
                COALESCE(NULLIF(t.service_type, ''), 'General Maintenance') AS service_type,
                COUNT(*) AS cnt
            FROM tickets t
            JOIN units u ON u.id = t.unit_id
            {$whereSql}
            GROUP BY u.code, u.name, COALESCE(NULLIF(t.service_type, ''), 'General Maintenance')
        ", $dateParams)->getResultArray();

        // Aggregate individual services: split comma-separated bundles multiplied by combo count.
        $serviceCounts = []; // "UNIT||Service Name" => ['unit_code'=>..,'unit_name'=>..,'name'=>..,'count'=>..]
        foreach ($ticketServiceRows as $tRow) {
            $uCode = strtoupper((string)($tRow['unit_code'] ?? 'FGMU'));
            $comboCount = max(0, (int) ($tRow['cnt'] ?? 0));
            if ($comboCount === 0) {
                continue;
            }
            $rawServices = explode(',', (string)($tRow['service_type'] ?? ''));
            $split = [];
            foreach ($rawServices as $part) {
                $name = trim($part);
                if ($name !== '') {
                    $split[] = $name;
                }
            }
            if (empty($split)) {
                $split[] = 'General Maintenance';
            }
            // De-duplicate identical services accidentally listed twice on one ticket
            $split = array_values(array_unique($split));
            foreach ($split as $serviceName) {
                $key = $uCode . '||' . $serviceName;
                if (!isset($serviceCounts[$key])) {
                    $serviceCounts[$key] = [
                        'unit_code' => $uCode,
                        'unit_name' => $tRow['unit_name'],
                        'name'      => $serviceName,
                        'count'     => 0,
                    ];
                }
                $serviceCounts[$key]['count'] += $comboCount;
            }
        }

        // Sort by count DESC so top services come first
        uasort($serviceCounts, fn($a, $b) => $b['count'] <=> $a['count']);

        $totalServiceRequestsAcross = array_sum(array_column($serviceCounts, 'count'));

        $serviceBreakdown = [];
        $serviceBreakdownByUnit = [
            'FGMU' => [
                'unit_code' => 'FGMU',
                'unit_name' => $unitFullNames['FGMU'] ?? 'Facilities & Grounds Management Unit',
                'total'     => 0,
                'services'  => [],
            ],
            'LEAU' => [
                'unit_code' => 'LEAU',
                'unit_name' => $unitFullNames['LEAU'] ?? 'Landscaping & Environmental Aesthetics Unit',
                'total'     => 0,
                'services'  => [],
            ],
            'SSU'  => [
                'unit_code' => 'SSU',
                'unit_name' => $unitFullNames['SSU'] ?? 'Safety & Security Services Unit',
                'total'     => 0,
                'services'  => [],
            ],
        ];

        foreach ($serviceCounts as $row) {
            $c = (int)$row['count'];
            $pct = $totalServiceRequestsAcross > 0 ? round(($c / $totalServiceRequestsAcross) * 100, 1) : 0;
            $uCode = strtoupper((string)($row['unit_code'] ?? 'FGMU'));

            $serviceBreakdown[] = [
                'unit_code' => $uCode,
                'unit_name' => $row['unit_name'],
                'name'      => $row['name'],
                'count'     => $c,
                'percent'   => $pct,
            ];

            if (isset($serviceBreakdownByUnit[$uCode])) {
                $serviceBreakdownByUnit[$uCode]['total'] += $c;
                $serviceBreakdownByUnit[$uCode]['services'][] = [
                    'unit_code' => $uCode,
                    'name'      => $row['name'],
                    'count'     => $c,
                    'percent'   => 0,
                ];
            }
        }

        // Calculate per-unit percent share for each service
        foreach ($serviceBreakdownByUnit as $uCode => &$uData) {
            $uTot = $uData['total'];
            foreach ($uData['services'] as &$sItem) {
                $sItem['percent'] = $uTot > 0 ? round(($sItem['count'] / $uTot) * 100, 1) : 0;
            }
            unset($sItem);
        }
        unset($uData);

        // 4. Completion SLA Health for the Period
        $healthConds = [];
        $healthParams = [];
        if ($periodBounds !== null) {
            $healthConds[] = \App\Libraries\DateRangeHelper::coalesceRange(['tf.created_at', 't.completed_at', 't.submitted_at'], $periodBounds, $healthParams);
        }
        $healthWhereSql = !empty($healthConds) ? "WHERE " . implode(" AND ", $healthConds) : "";

        $completionHealthRows = $db->query("
            SELECT 
                sub.unit_code,
                sub.completion_status,
                COUNT(*) AS count
            FROM (
                SELECT 
                    COALESCE(
                        u.code, 
                        CASE t.unit_id WHEN 1 THEN 'FGMU' WHEN 2 THEN 'LEAU' WHEN 3 THEN 'SSU' ELSE NULL END,
                        CASE 
                            WHEN t.id LIKE 'FGMU%' THEN 'FGMU' 
                            WHEN t.id LIKE 'LEAU%' THEN 'LEAU' 
                            WHEN t.id LIKE 'SSU%' THEN 'SSU' 
                            ELSE 'FGMU' 
                        END
                    ) AS unit_code,
                    CASE 
                        WHEN tf.completion_status = 'early' THEN 'early'
                        WHEN tf.completion_status = 'on-time' AND t.completed_at IS NOT NULL AND COALESCE(t.extended_completion_date, t.target_completion_date, t.project_target_date) IS NOT NULL AND DATE(t.completed_at) < DATE(COALESCE(t.extended_completion_date, t.target_completion_date, t.project_target_date)) THEN 'early'
                        ELSE tf.completion_status 
                    END AS completion_status
                FROM ticket_feedbacks tf
                JOIN tickets t ON t.id = tf.ticket_id
                LEFT JOIN units u ON u.id = t.unit_id
                {$healthWhereSql}
            ) sub
            GROUP BY 
                sub.unit_code,
                sub.completion_status
        ", $healthParams)->getResultArray();

        $unitHealthData = [
            'FGMU' => ['early' => 0, 'on-time' => 0, 'beyond-time' => 0, 'not-completed' => 0],
            'LEAU' => ['early' => 0, 'on-time' => 0, 'beyond-time' => 0, 'not-completed' => 0],
        ];

        $earlyFinished = 0;
        $onTime = 0;
        $beyondTime = 0;
        $notCompleted = 0;

        foreach ($completionHealthRows as $r) {
            $uCode = strtoupper(trim((string)($r['unit_code'] ?? '')));
            if (!in_array($uCode, ['FGMU', 'LEAU'])) {
                $uCode = 'FGMU';
            }
            $rawStatus = strtolower(trim((string)($r['completion_status'] ?? '')));
            $status = match($rawStatus) {
                'early'                                             => 'early',
                'on-time', 'on_time', 'ontime'                      => 'on-time',
                'beyond-time', 'beyond_time', 'overdue', 'overtime' => 'beyond-time',
                'not-completed', 'not_completed', 'incomplete'      => 'not-completed',
                default                                             => 'on-time',
            };
            $cnt = (int)$r['count'];

            if ($status === 'early') $earlyFinished += $cnt;
            elseif ($status === 'on-time') $onTime += $cnt;
            elseif ($status === 'beyond-time') $beyondTime += $cnt;
            elseif ($status === 'not-completed') $notCompleted += $cnt;

            if (isset($unitHealthData[$uCode][$status])) {
                $unitHealthData[$uCode][$status] += $cnt;
            }
        }

        $healthTotal = $earlyFinished + $onTime + $beyondTime + $notCompleted;

        // Failsafe fallback: If overall completion health has data but both unit buckets are 0,
        // map them to FGMU so the executive dashboard never fails to reflect registered timeline completions.
        $fgmuHealthSum = array_sum($unitHealthData['FGMU']);
        $leauHealthSum = array_sum($unitHealthData['LEAU']);
        if ($healthTotal > 0 && $fgmuHealthSum === 0 && $leauHealthSum === 0) {
            $unitHealthData['FGMU'] = [
                'early'         => $earlyFinished,
                'on-time'       => $onTime,
                'beyond-time'   => $beyondTime,
                'not-completed' => $notCompleted,
            ];
        }

        $buildHealthStats = function(array $counts) {
            $early = $counts['early'] ?? 0;
            $ontime = $counts['on-time'] ?? 0;
            $beyond = $counts['beyond-time'] ?? 0;
            $notcomp = $counts['not-completed'] ?? 0;
            $total = $early + $ontime + $beyond + $notcomp;

            return [
                'early_finished'         => $early,
                'on_time'                => $ontime,
                'beyond_time'            => $beyond,
                'not_completed'          => $notcomp,
                'total'                  => $total,
                'early_finished_percent' => $total > 0 ? round(($early / $total) * 100) : 0,
                'on_time_percent'        => $total > 0 ? round(($ontime / $total) * 100) : 0,
                'beyond_time_percent'    => $total > 0 ? round(($beyond / $total) * 100) : 0,
                'not_completed_percent'  => $total > 0 ? round(($notcomp / $total) * 100) : 0,
            ];
        };

        $completionHealthByUnit = [
            'FGMU' => $buildHealthStats($unitHealthData['FGMU']),
            'LEAU' => $buildHealthStats($unitHealthData['LEAU']),
        ];

        if (isset($units['FGMU'])) {
            $units['FGMU']['completion_health'] = $completionHealthByUnit['FGMU'];
        }
        if (isset($units['LEAU'])) {
            $units['LEAU']['completion_health'] = $completionHealthByUnit['LEAU'];
        }

        // 5. Top Delay Reasons
        $delayRows = $db->query("
            SELECT fdr.reason_label, COUNT(*) AS count
            FROM ticket_feedback_delay_items tfdi
            JOIN ticket_feedbacks tf ON tf.id = tfdi.feedback_id
            JOIN tickets t ON t.id = tf.ticket_id
            JOIN feedback_delay_reasons fdr ON fdr.id = tfdi.delay_reason_id
            {$healthWhereSql}
            GROUP BY tfdi.delay_reason_id, fdr.reason_label
            ORDER BY count DESC
            LIMIT 5
        ", $healthParams)->getResultArray();

        $delayReasons = array_map(fn($r) => [
            'reason' => $r['reason_label'],
            'count'  => (int)$r['count']
        ], $delayRows);

        // 5.5. Approval Delay Reasons (executive level)
        $appDelayConds = ["t.approval_delay_reason IS NOT NULL", "TRIM(t.approval_delay_reason) != ''"];
        $appDelayParams = [];
        if ($periodBounds !== null) {
            $appDelayConds[] = \App\Libraries\DateRangeHelper::coalesceRange(['t.approval_delayed_at', 't.submitted_at'], $periodBounds, $appDelayParams);
        }
        if ($unitFilter !== 'ALL' && isset(self::UNIT_MAP[$unitFilter])) {
            $appDelayConds[] = "t.unit_id = ?";
            $appDelayParams[] = self::UNIT_MAP[$unitFilter];
        }
        $appDelayWhereSql = "WHERE " . implode(" AND ", $appDelayConds);

        $appDelayRows = $db->query("
            SELECT TRIM(t.approval_delay_reason) AS reason, COUNT(*) AS count
            FROM tickets t
            {$appDelayWhereSql}
            GROUP BY TRIM(t.approval_delay_reason)
            ORDER BY count DESC
            LIMIT 10
        ", $appDelayParams)->getResultArray();

        $approvalDelayReasons = array_map(fn($r) => [
            'reason' => $r['reason'],
            'count'  => (int)$r['count']
        ], $appDelayRows);

        // 6. Annual Trend (tickets per unit per month for the selected year)
        $trendYear = $year ?: $currentYear;
        $trendBounds = \App\Libraries\DateRangeHelper::buildPeriodBounds('year', $trendYear);
        $trendParams = [];
        $trendDateSql = \App\Libraries\DateRangeHelper::singleColumnRange('t.submitted_at', $trendBounds, $trendParams);
        $trend = $db->query("
            SELECT
                u.code AS unit_code,
                MONTH(t.submitted_at) AS month,
                COUNT(*) AS ticket_count
            FROM tickets t
            JOIN units u ON u.id = t.unit_id
            WHERE {$trendDateSql}
            GROUP BY t.unit_id, u.code, MONTH(t.submitted_at)
            ORDER BY t.unit_id, MONTH(t.submitted_at)
        ", $trendParams)->getResultArray();

        // 7. Materials Consumption & Cost Summary
        $matConds = [];
        $matParams = [];

        if ($periodBounds !== null) {
            $matConds[] = \App\Libraries\DateRangeHelper::coalesceRange(['tm.created_at', 't.completed_at', 't.submitted_at'], $periodBounds, $matParams);
        }

        if ($unitFilter !== 'ALL' && isset(self::UNIT_MAP[$unitFilter])) {
            $matConds[] = "t.unit_id = ?";
            $matParams[] = self::UNIT_MAP[$unitFilter];
        }

        $matWhereSql = !empty($matConds) ? "WHERE " . implode(" AND ", $matConds) : "";

        $totalMaterialsWorth = 0.0;
        $totalMaterialsQuantity = 0.0;
        $totalMaterialsRecords = 0;
        $unitMaterialsWorth = [
            'FGMU' => 0.0,
            'LEAU' => 0.0,
            'SSU'  => 0.0,
        ];
        $unitMaterialsCount = [
            'FGMU' => 0,
            'LEAU' => 0,
            'SSU'  => 0,
        ];
        $materialsItems = [];

        if (!$includeMaterialItems) {
            // Fast SQL-only summary aggregation (omits raw itemized ledger array)
            $aggRows = $db->query("
                SELECT
                    u.code AS unit_code,
                    COUNT(*) AS record_count,
                    SUM(COALESCE(tm.quantity, 1)) AS total_qty,
                    SUM(CASE WHEN tm.total_price > 0 THEN tm.total_price ELSE (COALESCE(tm.quantity, 1) * COALESCE(tm.unit_price, 0)) END) AS total_worth
                FROM ticket_materials tm
                LEFT JOIN ticket_assignments ta ON ta.id = tm.assignment_id
                JOIN tickets t ON t.id = COALESCE(tm.ticket_id, ta.ticket_id)
                JOIN units u ON u.id = t.unit_id
                {$matWhereSql}
                GROUP BY u.code
            ", $matParams)->getResultArray();

            foreach ($aggRows as $aRow) {
                $uCode = strtoupper((string) ($aRow['unit_code'] ?? 'FGMU'));
                $cnt = (int) ($aRow['record_count'] ?? 0);
                $qty = (float) ($aRow['total_qty'] ?? 0);
                $worth = (float) ($aRow['total_worth'] ?? 0);

                $totalMaterialsRecords += $cnt;
                $totalMaterialsQuantity += $qty;
                $totalMaterialsWorth += $worth;

                if (isset($unitMaterialsWorth[$uCode])) {
                    $unitMaterialsWorth[$uCode] += $worth;
                    $unitMaterialsCount[$uCode] += $cnt;
                }
            }
        } else {
            $materialRows = $db->query("
                SELECT
                    tm.id,
                    tm.material_name,
                    tm.quantity,
                    COALESCE(NULLIF(TRIM(tm.unit_measurement), ''), 'pcs') AS unit_measurement,
                    tm.unit_price,
                    CASE 
                        WHEN tm.total_price > 0 THEN tm.total_price 
                        ELSE (tm.quantity * tm.unit_price) 
                    END AS total_price,
                    tm.created_at,
                    COALESCE(tm.ticket_id, ta.ticket_id) AS ticket_id,
                    t.title AS ticket_title,
                    t.service_type,
                    t.unit_id,
                    u.code AS unit_code,
                    u.name AS unit_name
                FROM ticket_materials tm
                LEFT JOIN ticket_assignments ta ON ta.id = tm.assignment_id
                JOIN tickets t ON t.id = COALESCE(tm.ticket_id, ta.ticket_id)
                JOIN units u ON u.id = t.unit_id
                {$matWhereSql}
                ORDER BY tm.created_at DESC, tm.id DESC
            ", $matParams)->getResultArray();

            foreach ($materialRows as $mRow) {
                $qty   = (float) ($mRow['quantity'] ?? 1);
                $price = (float) ($mRow['unit_price'] ?? 0);
                $tot   = (float) ($mRow['total_price'] ?? ($qty * $price));
                $uCode = strtoupper((string) ($mRow['unit_code'] ?? 'FGMU'));

                $totalMaterialsWorth += $tot;
                $totalMaterialsQuantity += $qty;
                $totalMaterialsRecords++;

                if (isset($unitMaterialsWorth[$uCode])) {
                    $unitMaterialsWorth[$uCode] += $tot;
                    $unitMaterialsCount[$uCode]++;
                }

                $materialsItems[] = [
                    'id'               => (int) $mRow['id'],
                    'material_name'    => $mRow['material_name'],
                    'quantity'         => $qty,
                    'unit_measurement' => $mRow['unit_measurement'],
                    'unit_price'       => $price,
                    'total_price'      => $tot,
                    'ticket_id'        => $mRow['ticket_id'],
                    'ticket_title'     => $mRow['service_type'] ?: ($mRow['ticket_title'] ?: 'General Maintenance'),
                    'service_type'     => $mRow['service_type'] ?: ($mRow['ticket_title'] ?: 'General Maintenance'),
                    'job_particulars'  => $mRow['ticket_title'] ?: '',
                    'unit_code'        => $uCode,
                    'created_at'       => $mRow['created_at'],
                ];
            }
        }

        $materialsSummary = [
            'total_worth'      => round($totalMaterialsWorth, 2),
            'total_quantity'   => round($totalMaterialsQuantity, 2),
            'total_records'    => $totalMaterialsRecords,
            'by_unit'          => [
                'FGMU' => [
                    'total_worth' => round($unitMaterialsWorth['FGMU'], 2),
                    'count'       => $unitMaterialsCount['FGMU'],
                ],
                'LEAU' => [
                    'total_worth' => round($unitMaterialsWorth['LEAU'], 2),
                    'count'       => $unitMaterialsCount['LEAU'],
                ],
                'SSU'  => [
                    'total_worth' => round($unitMaterialsWorth['SSU'], 2),
                    'count'       => $unitMaterialsCount['SSU'],
                ],
            ],
            'items'            => $materialsItems,
        ];

        // Current user / director info
        $currentUser = $this->currentUser();
        $directorName = trim(($currentUser['first_name'] ?? '') . ' ' . ($currentUser['last_name'] ?? ''));
        if (empty($directorName)) {
            $directorName = "Office of the Director, General Services Office";
        }

        $responsePayload = [
            'filter' => [
                'period'       => $period,
                'year'         => $year,
                'quarter'      => $quarter,
                'month'        => $month,
                'date'         => $targetDate,
                'unit'         => $unitFilter,
                'label'        => $periodLabel,
                'report_title' => $reportTitle,
                'report_type'  => $reportType,
            ],
            'available_years' => $availableYears,
            'summary' => [
                'total_requests'        => $totalRequestsAcross,
                'total_service_requests'=> $totalServiceRequestsAcross,
                'total_unresolved'      => max(0, $totalRequestsAcross - ($totalResolvedAcross + $totalDeclinedAcross)),
                'total_resolved'        => $totalResolvedAcross,
                'total_declined'        => $totalDeclinedAcross,
                'total_pending'         => $totalPendingAcross,
                'total_processing'      => $totalProcessingAcross,
                'total_scheduled'       => $totalScheduledAcross,
                'total_active_working'  => $totalActiveWorkingAcross,
                'completion_rate'       => min(100, $overallCompletionRate),
                'total_materials_worth' => round($totalMaterialsWorth, 2),
                'overall_ratings'       => $overallRatings,
            ],
            'units'                     => $units,
            'service_breakdown'         => $serviceBreakdown,
            'service_breakdown_by_unit' => $serviceBreakdownByUnit,
            'materials_summary'   => $materialsSummary,
            'completion_health'   => [
                'early_finished'        => $earlyFinished,
                'on_time'               => $onTime,
                'beyond_time'           => $beyondTime,
                'not_completed'         => $notCompleted,
                'total'                 => $healthTotal,
                'early_finished_percent'=> $healthTotal > 0 ? round(($earlyFinished / $healthTotal) * 100) : 0,
                'on_time_percent'       => $healthTotal > 0 ? round(($onTime / $healthTotal) * 100) : 0,
                'beyond_time_percent'   => $healthTotal > 0 ? round(($beyondTime / $healthTotal) * 100) : 0,
                'not_completed_percent' => $healthTotal > 0 ? round(($notCompleted / $healthTotal) * 100) : 0,
            ],
            'completion_health_by_unit' => $completionHealthByUnit,
            'delay_reasons'           => $delayReasons,
            'approval_delay_reasons'  => $approvalDelayReasons,
            'trends'                  => $trend,
            'director_name'       => $directorName,
            'generated_at'        => date('F j, Y, g:i A'),
            'generated_iso'       => date('c'),
        ];

        try {
            cache()->save($cacheKey, $responsePayload, 45);
        } catch (\Throwable $e) {
            // Non-fatal
        }

        return $this->successResponse('Executive analytics retrieved.', $responsePayload);
    }

    /**
     * Get per-unit analytics breakdown.
     */
    public function unitAnalytics(string $unitCode): ResponseInterface
    {
        $unitId = self::UNIT_MAP[strtoupper($unitCode)] ?? null;
        if (!$unitId) {
            return $this->errorResponse("Unknown unit code: {$unitCode}.");
        }

        if ($forbidden = $this->assertUnitAccess($unitId)) {
            return $forbidden;
        }

        $stats   = $this->ticketModel->getStatsByUnit($unitId);
        $ratings = $this->feedbackModel->getUnitAverageRatings($unitId);

        // Top delay reasons for this unit
        $db = Database::connect();
        $delayReasons = $db->query("
            SELECT fdr.reason_label, COUNT(*) AS count
            FROM ticket_feedback_delay_items tfdi
            JOIN ticket_feedbacks tf ON tf.id = tfdi.feedback_id
            JOIN tickets t ON t.id = tf.ticket_id
            JOIN feedback_delay_reasons fdr ON fdr.id = tfdi.delay_reason_id
            WHERE t.unit_id = ?
            GROUP BY tfdi.delay_reason_id, fdr.reason_label
            ORDER BY count DESC
            LIMIT 5
        ", [$unitId])->getResultArray();

        return $this->successResponse("Unit analytics for {$unitCode}.", [
            'unit'          => strtoupper($unitCode),
            'stats'         => $stats,
            'avg_ratings'   => $ratings,
            'top_delays'    => $delayReasons,
        ]);
    }
}
