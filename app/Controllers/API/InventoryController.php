<?php

namespace App\Controllers\API;

use App\Controllers\BaseController;
use App\Models\AccountActivityLogModel;
use App\Models\InventoryItemModel;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Database;

/**
 * InventoryController - Handles LEAU inventory management.
 *
 * Mirrors Personnel Management:
 * - CRUD operations for inventory items
 * - Search, filter by category
 * - Status tracking (available, assigned, maintenance, retired)
 */
class InventoryController extends BaseController
{
    private InventoryItemModel $inventoryModel;
    private AccountActivityLogModel $activityLogModel;

    public function __construct()
    {
        $this->inventoryModel   = new InventoryItemModel();
        $this->activityLogModel = new AccountActivityLogModel();
    }

    private function resolveTargetUnitId(?string $unitParam = null): int
    {
        if (!empty($unitParam)) {
            $resolved = $this->resolveUnitId($unitParam);
            if ($resolved !== null) {
                return $resolved;
            }
        }
        $userUnit = $this->currentUserUnitId();
        if ($userUnit !== null && in_array($userUnit, [1, 2], true)) {
            return $userUnit;
        }
        return 2; // Default to LEAU for campus-wide roles when unspecified
    }

    /**
     * Get all inventory items with pagination and filters.
     * GET /api/v1/inventory?unit=&category=&status=&search=&page=&per_page=
     */
    public function index(): ResponseInterface
    {
        $targetUnitId = $this->resolveTargetUnitId($this->request->getGet('unit') ?? $this->request->getGet('unit_id'));
        if ($forbidden = $this->assertUnitAccess($targetUnitId)) {
            return $forbidden;
        }

        $category = sanitize_string($this->request->getGet('category') ?? '');
        $status   = sanitize_string($this->request->getGet('status') ?? '');
        $search   = sanitize_string($this->request->getGet('search') ?? '');
        $page     = max(1, (int) ($this->request->getGet('page') ?? 1));
        $perPage  = min(500, max(1, (int) ($this->request->getGet('per_page') ?? 50)));

        $items = $this->inventoryModel->getFiltered($category, $status, $search, $perPage, ($page - 1) * $perPage, $targetUnitId);
        $total = $this->inventoryModel->countFiltered($category, $status, $search, $targetUnitId);

        return $this->successResponse('Inventory items retrieved.', [
            'items'      => $items,
            'total'      => $total,
            'page'       => $page,
            'per_page'   => $perPage,
            'total_pages'=> ceil($total / $perPage),
        ]);
    }

    /**
     * Get a single inventory item.
     * GET /api/v1/inventory/{id}
     */
    public function show(int $id): ResponseInterface
    {
        $item = $this->inventoryModel->find($id);

        if (!$item) {
            return $this->notFoundResponse('Inventory item');
        }

        if ($forbidden = $this->assertUnitAccess((int) $item['unit_id'])) {
            return $forbidden;
        }

        return $this->successResponse('Inventory item retrieved.', ['item' => $item]);
    }

    /**
     * Create a new inventory item.
     * POST /api/v1/inventory
     */
    public function create(): ResponseInterface
    {
        $body = $this->request->getJSON(true) ?? [];
        $targetUnitId = $this->resolveTargetUnitId($body['unit'] ?? $body['unit_id'] ?? null);

        if ($forbidden = $this->assertUnitAccess($targetUnitId)) {
            return $forbidden;
        }

        $role = $this->currentUserRole();
        if (!in_array($role, ['admin', 'superadmin'], true)) {
            $unitName = ($targetUnitId === 1) ? 'FGMU' : 'LEAU';
            return $this->forbiddenResponse("Only {$unitName} Admin can create inventory items.");
        }

        // Validation
        $name = sanitize_string($body['name'] ?? '');
        if (empty($name)) {
            return $this->errorResponse('Item name is required.', ['name' => ['Item name is required.']], ResponseInterface::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Supported inventory categories:
        // Tools, equipment, and others are supported across both units.
        // LEAU additionally maintains plants; FGMU maintains tools & equipment.
        $rawCategory = sanitize_string($body['category'] ?? '');
        $validCategories = ($targetUnitId === 2)
            ? ['plants', 'tools', 'equipment', 'materials', 'others']
            : ['tools', 'equipment', 'materials', 'others'];
        $defaultCat = ($targetUnitId === 2 && !empty($rawCategory) && $rawCategory === 'plants') ? 'plants' : 'tools';
        $category = in_array($rawCategory, $validCategories, true) ? $rawCategory : $defaultCat;

        $quantityTotal = max(1, (int) ($body['quantity_total'] ?? 1));

        $data = [
            'unit_id'           => $targetUnitId,
            'name'              => $name,
            'model'             => sanitize_string($body['model'] ?? ''),
            'category'          => $category,
            'serial_number'     => sanitize_string($body['serial_number'] ?? ''),
            'quantity_total'    => $quantityTotal,
            'quantity_available'=> $quantityTotal,
            'condition_status'  => sanitize_string($body['condition_status'] ?? 'good'),
            'location'          => sanitize_string($body['location'] ?? ''),
            'description'       => sanitize_string($body['description'] ?? ''),
            'is_active'          => isset($body['is_active']) ? (int) (bool) $body['is_active'] : 1,
            'created_by'        => $this->currentUserId(),
            'created_at'        => date('Y-m-d H:i:s'),
            'updated_at'        => date('Y-m-d H:i:s'),
        ];

        $id = $this->inventoryModel->insert($data, true);

        if (!$id) {
            return $this->errorResponse('Failed to create inventory item.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }

        $this->activityLogModel->logEvent([
            'actor_id'   => $this->currentUserId(),
            'event_type' => 'INVENTORY_CREATED',
            'severity'   => 'info',
            'details'    => "Created inventory item #{$id}: {$name} (Unit: {$targetUnitId}, Category: {$category}, Qty: {$quantityTotal})",
            'metadata'   => ['inventory_id' => $id, 'unit_id' => $targetUnitId, 'category' => $category, 'quantity_total' => $quantityTotal],
        ]);

        return $this->successResponse('Inventory item created successfully.', ['item' => $this->inventoryModel->find($id)], ResponseInterface::HTTP_CREATED);
    }

    /**
     * Update an inventory item.
     * PATCH /api/v1/inventory/{id}
     */
    public function update(int $id): ResponseInterface
    {
        $db = Database::connect();
        $db->transStart();

        $item = $db->query('SELECT * FROM inventory_items WHERE id = ? FOR UPDATE', [$id])->getRowArray();
        if (!$item) {
            $db->transRollback();
            return $this->notFoundResponse('Inventory item');
        }

        if ($forbidden = $this->assertUnitAccess((int) $item['unit_id'])) {
            $db->transRollback();
            return $forbidden;
        }

        $role = $this->currentUserRole();
        if (!in_array($role, ['admin', 'superadmin'], true)) {
            $db->transRollback();
            return $this->forbiddenResponse('You do not have permission to update inventory items.');
        }

        $body = $this->request->getJSON(true) ?? [];

        $updateData = ['updated_at' => date('Y-m-d H:i:s')];
        $changedFields = [];

        $allowedFields = [
            'name' => 'name',
            'model' => 'model',
            'category' => 'category',
            'serial_number' => 'serial_number',
            'quantity_total' => 'quantity_total',
            'condition_status' => 'condition_status',
            'location' => 'location',
            'description' => 'description',
            'is_active' => 'is_active',
        ];

        foreach ($allowedFields as $inputKey => $dbKey) {
            if (isset($body[$inputKey])) {
                $newValue = $body[$inputKey];
                $oldValue = $item[$dbKey] ?? null;

                // Category rule enforcement
                if ($inputKey === 'category') {
                    $itemUnit = (int) $item['unit_id'];
                    $catVal = sanitize_string($newValue);
                    $validCats = ($itemUnit === 2)
                        ? ['plants', 'tools', 'equipment', 'materials', 'others']
                        : ['tools', 'equipment', 'materials', 'others'];
                    if (!in_array($catVal, $validCats, true)) {
                        $catVal = ($itemUnit === 2) ? 'plants' : 'tools';
                    }
                    if ($catVal !== $oldValue) {
                        $updateData['category'] = $catVal;
                        $changedFields[] = "category: {$oldValue} -> {$catVal}";
                    }
                    continue;
                }

                // Special handling for quantity_total - adjust available accordingly
                if ($inputKey === 'quantity_total') {
                    $newQty = max(1, (int) $newValue);
                    $diff = $newQty - (int) $oldValue;
                    $updateData['quantity_total'] = $newQty;
                    $updateData['quantity_available'] = max(0, (int) $item['quantity_available'] + $diff);
                    $changedFields[] = "quantity_total: {$oldValue} -> {$newQty} (available adjusted by {$diff})";
                    continue;
                }

                // Special handling for is_active
                if ($inputKey === 'is_active') {
                    $updateData[$dbKey] = (bool) $newValue;
                    $changedFields[] = "{$dbKey}: " . ($oldValue ? 'true' : 'false') . " -> " . ((bool) $newValue ? 'true' : 'false');
                    continue;
                }

                $sanitized = sanitize_string($newValue);
                if ($sanitized !== $oldValue) {
                    $updateData[$dbKey] = $sanitized;
                    $changedFields[] = "{$dbKey}: {$oldValue} -> {$sanitized}";
                }
            }
        }

        if (empty($updateData) || count($updateData) === 1) {
            $db->transComplete();
            return $this->successResponse('No changes made.', ['item' => $item]);
        }

        $this->inventoryModel->update($id, $updateData);
        $db->transComplete();

        if ($db->transStatus() === false) {
            return $this->errorResponse('Failed to update inventory item.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }

        $this->activityLogModel->logEvent([
            'actor_id'   => $this->currentUserId(),
            'event_type' => 'INVENTORY_UPDATED',
            'severity'   => 'info',
            'details'    => "Updated inventory item #{$id}: " . implode('; ', $changedFields),
            'metadata'   => ['inventory_id' => $id, 'changes' => $changedFields],
        ]);

        return $this->successResponse('Inventory item updated successfully.', ['item' => $this->inventoryModel->find($id)]);
    }

    /**
     * Delete an inventory item (soft delete by setting is_active = 0).
     * DELETE /api/v1/inventory/{id}
     */
    public function delete(int $id): ResponseInterface
    {
        $item = $this->inventoryModel->find($id);
        if (!$item) {
            return $this->notFoundResponse('Inventory item');
        }

        if ($forbidden = $this->assertUnitAccess((int) $item['unit_id'])) {
            return $forbidden;
        }

        $role = $this->currentUserRole();
        if (!in_array($role, ['admin', 'superadmin'], true)) {
            return $this->forbiddenResponse('You do not have permission to delete inventory items.');
        }

        // Check if item has active borrowings
        $db = Database::connect();
        $activeBorrowings = $db->table('borrowing_requests')
            ->where('assigned_inventory_id', $id)
            ->whereIn('status', ['inventory_assigned', 'ready_for_pickup', 'picked_up', 'overdue'])
            ->countAllResults();

        if ($activeBorrowings > 0) {
            // Soft delete only
            $this->inventoryModel->update($id, [
                'is_active'  => 0,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
            $this->activityLogModel->logEvent([
                'actor_id'   => $this->currentUserId(),
                'event_type' => 'INVENTORY_DEACTIVATED',
                'severity'   => 'notice',
                'details'    => "Item #{$id} has active borrowings; set to inactive instead of hard delete.",
                'metadata'   => ['inventory_id' => $id],
            ]);
            return $this->successResponse('Inventory item has active borrowings. Set to inactive instead.', ['item' => $this->inventoryModel->find($id)]);
        }

        // Hard delete if no active borrowings
        $this->inventoryModel->delete($id);
        $this->activityLogModel->logEvent([
            'actor_id'   => $this->currentUserId(),
            'event_type' => 'INVENTORY_DELETED',
            'severity'   => 'warning',
            'details'    => "Permanently deleted inventory item #{$id}: {$item['name']}",
            'metadata'   => ['inventory_id' => $id, 'name' => $item['name']],
        ]);

        return $this->successResponse('Inventory item deleted successfully.');
    }

    /**
     * Adjust available quantity of an inventory item.
     * PATCH /api/v1/inventory/{id}/adjust-quantity
     */
    public function adjustQuantity(int $id): ResponseInterface
    {
        $db = Database::connect();
        $db->transStart();

        $item = $db->query('SELECT * FROM inventory_items WHERE id = ? FOR UPDATE', [$id])->getRowArray();
        if (!$item) {
            $db->transRollback();
            return $this->notFoundResponse('Inventory item');
        }

        if ($forbidden = $this->assertUnitAccess((int) $item['unit_id'])) {
            $db->transRollback();
            return $forbidden;
        }

        $role = $this->currentUserRole();
        if (!in_array($role, ['admin', 'superadmin'], true)) {
            $db->transRollback();
            return $this->forbiddenResponse('You do not have permission to adjust inventory quantity.');
        }

        $body = $this->request->getJSON(true) ?? [];
        $newQuantity = (int) ($body['new_quantity'] ?? 0);

        if ($newQuantity < 0 || $newQuantity > (int) $item['quantity_total']) {
            $db->transRollback();
            return $this->errorResponse("Invalid quantity. Must be between 0 and {$item['quantity_total']}.", ['new_quantity' => ['Invalid quantity.']], ResponseInterface::HTTP_UNPROCESSABLE_ENTITY);
        }

        $oldAvailable = (int) $item['quantity_available'];
        $this->inventoryModel->update($id, [
            'quantity_available' => $newQuantity,
            'updated_at'         => date('Y-m-d H:i:s'),
        ]);
        $db->transComplete();

        if ($db->transStatus() === false) {
            return $this->errorResponse('Failed to adjust quantity.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }

        $this->activityLogModel->logEvent([
            'actor_id'   => $this->currentUserId(),
            'event_type' => 'INVENTORY_QUANTITY_ADJUSTED',
            'severity'   => 'info',
            'details'    => "Inventory item #{$id} available quantity changed from {$oldAvailable} to {$newQuantity} (Total: {$item['quantity_total']})",
            'metadata'   => ['inventory_id' => $id, 'old_available' => $oldAvailable, 'new_available' => $newQuantity],
        ]);

        return $this->successResponse('Quantity adjusted successfully.', [
            'item' => $this->inventoryModel->find($id),
        ]);
    }

    /**
     * Get inventory categories for filter dropdown.
     * GET /api/v1/inventory/categories?unit=
     */
    public function categories(): ResponseInterface
    {
        $targetUnitId = $this->resolveTargetUnitId($this->request->getGet('unit') ?? $this->request->getGet('unit_id'));
        if ($forbidden = $this->assertUnitAccess($targetUnitId)) {
            return $forbidden;
        }

        if ($targetUnitId === 2) {
            $categories = [
                ['value' => 'tools',        'label' => 'Tools'],
                ['value' => 'equipment',    'label' => 'Equipment'],
                ['value' => 'plants',       'label' => 'Plants'],
                ['value' => 'materials',    'label' => 'Materials'],
                ['value' => 'others',       'label' => 'Others'],
            ];
        } else {
            $categories = [
                ['value' => 'tools',        'label' => 'Tools'],
                ['value' => 'equipment',    'label' => 'Equipment'],
                ['value' => 'materials',    'label' => 'Materials'],
                ['value' => 'others',       'label' => 'Others'],
            ];
        }

        return $this->successResponse('Inventory categories retrieved.', [
            'categories' => $categories,
        ]);
    }

    /**
     * Get inventory stats.
     * GET /api/v1/inventory/stats?unit=
     */
    public function stats(): ResponseInterface
    {
        $targetUnitId = $this->resolveTargetUnitId($this->request->getGet('unit') ?? $this->request->getGet('unit_id'));
        if ($forbidden = $this->assertUnitAccess($targetUnitId)) {
            return $forbidden;
        }

        $db = Database::connect();

        $total = $db->table('inventory_items')->where('unit_id', $targetUnitId)->where('is_active', 1)->countAllResults();
        $available = $db->table('inventory_items')->where('unit_id', $targetUnitId)->where('is_active', 1)->where('quantity_available >', 0)->countAllResults();
        $lowStock = $db->table('inventory_items')->where('unit_id', $targetUnitId)->where('is_active', 1)->where('quantity_available', 0)->countAllResults();
        $byCategory = $db->table('inventory_items')
            ->select('category, COUNT(*) as count')
            ->where('unit_id', $targetUnitId)
            ->where('is_active', 1)
            ->groupBy('category')
            ->get()->getResultArray();

        return $this->successResponse('Inventory stats retrieved.', [
            'total_items'      => $total,
            'available_items'  => $available,
            'out_of_stock'     => $lowStock,
            'by_category'      => $byCategory,
        ]);
    }
}