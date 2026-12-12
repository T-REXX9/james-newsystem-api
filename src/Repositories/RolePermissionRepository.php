<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database;
use App\Support\LegacyPermissionMapper;
use App\Support\ActionPermissionPolicy;
use PDO;

final class RolePermissionRepository
{
    private LegacyPermissionMapper $legacyPermissions;

    /** @var array<string, array<int, string>> */
    private array $permissionCache = [];

    /** @var array<string, array<int, array{module_id: string, can_add: bool, can_edit: bool, can_delete: bool}>> */
    private array $actionPermissionCache = [];
    private ?bool $hasAccountAccessRightsColumn = null;
    private ?bool $hasAccountActionPermissionsColumn = null;

    public function __construct(private readonly Database $db)
    {
        $this->legacyPermissions = new LegacyPermissionMapper($db->pdo());
    }

    /**
     * Fetch permissions for a given role (ltype/group_id).
     *
     * @return array<int, string>
     */
    public function getPermissionsForRole(int $mainId, int $groupId): array
    {
        $cacheKey = "{$mainId}:{$groupId}";
        if (isset($this->permissionCache[$cacheKey])) {
            return $this->permissionCache[$cacheKey];
        }

        if ($this->isCompanyOwnerGroup($groupId)) {
            $this->permissionCache[$cacheKey] = ['*'];
            return ['*'];
        }

        $rights = $this->legacyPermissions->getAccessRightsForGroup($mainId, $groupId);
        if (count(array_diff($rights, ['home'])) === 0) {
            $defaultRights = $this->getCoreRoleDefaultRights($groupId);
            if ($defaultRights !== []) {
                $rights = $defaultRights;
            }
        }
        $this->permissionCache[$cacheKey] = $rights;

        return $rights;
    }

    /**
     * Check if a role has access to a specific module.
     */
    public function hasPermission(int $mainId, int $groupId, string $moduleId): bool
    {
        $permissions = $this->getPermissionsForRole($mainId, $groupId);
        return in_array($moduleId, $permissions, true);
    }

    /**
     * Get action-level permissions (add/edit/delete) for a role.
     *
     * @return array<int, array{page_id: int, module_id: string, can_add: bool, can_edit: bool, can_delete: bool}>
     */
    public function getActionPermissions(int $mainId, int $groupId): array
    {
        $cacheKey = "{$mainId}:{$groupId}";
        if (isset($this->actionPermissionCache[$cacheKey])) {
            return $this->actionPermissionCache[$cacheKey];
        }

        $stmt = $this->db->pdo()->prepare(
            'SELECT lpageno, lstatus, ladd_action, ledit_action, ldelete_action
             FROM tblweb_permission
             WHERE lmain_id = :main_id
               AND lgroup = :group_id
               AND lstatus = 1'
        );
        $stmt->execute([
            'main_id' => $mainId,
            'group_id' => $groupId,
        ]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'page_id' => (int) ($row['lpageno'] ?? 0),
                'can_add' => (int) ($row['ladd_action'] ?? 0) === 1,
                'can_edit' => (int) ($row['ledit_action'] ?? 0) === 1,
                'can_delete' => (int) ($row['ldelete_action'] ?? 0) === 1,
            ];
        }

        $this->actionPermissionCache[$cacheKey] = $result;
        return $result;
    }

    /**
     * Get action permissions mapped by module ID.
     *
     * @return array<string, array{can_add: bool, can_edit: bool, can_delete: bool}>
     */
    public function getActionPermissionsByModule(int $mainId, int $groupId): array
    {
        $actionPerms = $this->getActionPermissions($mainId, $groupId);
        $moduleActions = [];

        $moduleRights = $this->getPermissionsForRole($mainId, $groupId);

        // Map page-level action permissions to module-level
        // For Owner (type 1), grant all actions
        foreach ($moduleRights as $moduleId) {
            if ($moduleId === 'home') {
                continue;
            }
            $moduleActions[$moduleId] = [
                'can_add' => true,
                'can_edit' => true,
                'can_delete' => true,
            ];
        }

        // Override with actual action permissions from tblweb_permission
        foreach ($actionPerms as $perm) {
            // Find which modules correspond to this page_id
            $pageModules = $this->legacyPermissions->getAccessRightsForGroup($mainId, $groupId);
            foreach ($pageModules as $moduleId) {
                if (isset($moduleActions[$moduleId])) {
                    $moduleActions[$moduleId] = [
                        'can_add' => $perm['can_add'],
                        'can_edit' => $perm['can_edit'],
                        'can_delete' => $perm['can_delete'],
                    ];
                }
            }
        }

        return $moduleActions;
    }

    /**
     * Resolve the effective action permissions for one account.
     * Account-specific settings take precedence over the legacy group rows.
     *
     * @return array{global: array<string, bool>, pages: array<string, array<string, bool>>}
     */
    public function getActionPermissionsForAccount(int $mainId, int $accountId, int $groupId): array
    {
        if ($this->accountActionPermissionsColumnExists()) {
            $stmt = $this->db->pdo()->prepare(
                'SELECT laction_permissions
                 FROM tblaccount
                 WHERE lid = :account_id AND lmother_id = :main_id
                 LIMIT 1'
            );
            $stmt->execute(['account_id' => $accountId, 'main_id' => $mainId]);
            $stored = $stmt->fetchColumn();
            if (is_string($stored) && trim($stored) !== '') {
                $decoded = json_decode($stored, true);
                if (is_array($decoded)) {
                    return ActionPermissionPolicy::normalizePagePermissions($decoded);
                }
            }

            // An account without an explicit override inherits its group's
            // page defaults, preserving the group as the preset source.
            return $this->getGroupActionPermissions($mainId, $groupId);
        }

        $legacy = $this->getActionPermissions($mainId, $groupId);
        if ($legacy === []) {
            return ActionPermissionPolicy::normalizePagePermissions(null);
        }

        $result = ActionPermissionPolicy::DEFAULTS;
        foreach ($legacy as $permission) {
            $result['can_add'] = $result['can_add'] && (bool) ($permission['can_add'] ?? false);
            $result['can_edit'] = $result['can_edit'] && (bool) ($permission['can_edit'] ?? false);
            $result['can_delete'] = $result['can_delete'] && (bool) ($permission['can_delete'] ?? false);
        }

        return ActionPermissionPolicy::normalizePagePermissions($result);
    }

    /** @return array{global: array<string, bool>, pages: array<string, array<string, bool>>} */
    private function getGroupActionPermissions(int $mainId, int $groupId): array
    {
        try {
            $stmt = $this->db->pdo()->prepare(
                'SELECT action_permissions FROM access_groups WHERE main_id = :main_id AND id = :group_id LIMIT 1'
            );
            $stmt->execute(['main_id' => $mainId, 'group_id' => $groupId]);
            $stored = $stmt->fetchColumn();
            if (is_string($stored) && trim($stored) !== '') {
                $decoded = json_decode($stored, true);
                if (is_array($decoded)) return ActionPermissionPolicy::normalizePagePermissions($decoded);
            }
        } catch (\Throwable) {
            // Older installations may not have the optional Access Group column.
        }

        $legacy = $this->getActionPermissions($mainId, $groupId);
        if ($legacy === []) return ActionPermissionPolicy::normalizePagePermissions(null);
        $global = ActionPermissionPolicy::DEFAULTS;
        foreach ($legacy as $permission) {
            $global['can_add'] = $global['can_add'] && (bool) ($permission['can_add'] ?? false);
            $global['can_edit'] = $global['can_edit'] && (bool) ($permission['can_edit'] ?? false);
            $global['can_delete'] = $global['can_delete'] && (bool) ($permission['can_delete'] ?? false);
        }
        return ActionPermissionPolicy::normalizePagePermissions($global);
    }

    /**
     * @param array<string, mixed> $permissions
     */
    public function saveActionPermissionsForAccount(int $mainId, int $accountId, array $permissions): void
    {
        if (!$this->accountActionPermissionsColumnExists()) {
            throw new \RuntimeException(
                'Per-account action permissions cannot be saved because tblaccount.laction_permissions is missing. Apply api/migrations/040_add_account_action_permissions.sql.'
            );
        }

        $stmt = $this->db->pdo()->prepare(
            'UPDATE tblaccount
             SET laction_permissions = :permissions
             WHERE lid = :account_id AND lmother_id = :main_id
             LIMIT 1'
        );
        $stmt->execute([
            'permissions' => json_encode(ActionPermissionPolicy::normalizePagePermissions($permissions), JSON_THROW_ON_ERROR),
            'account_id' => $accountId,
            'main_id' => $mainId,
        ]);
    }

    /**
     * Fetch all roles from tblusertype.
     *
     * @return array<int, array{id: int, name: string, description: string}>
     */
    public function getAllRoles(int $mainId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT
                CAST(ut.lid AS SIGNED) AS id,
                COALESCE(ut.ltype_name, \'\') AS name,
                COALESCE(ut.ldesc, \'\') AS description
             FROM tblusertype ut
             WHERE ut.lid != 7
               AND (
                 ut.lmain_id = :main_id
                 OR COALESCE(ut.lmain_id, 0) = 0
               )
             ORDER BY ut.ltype_name ASC'
        );
        $stmt->bindValue('main_id', $mainId, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Get the default permissions for a role type.
     * Used when creating new users to assign initial permissions.
     *
     * @return array<int, string>
     */
    public function getRoleDefaultPermissions(int $mainId, int $groupId): array
    {
        return $this->getPermissionsForRole($mainId, $groupId);
    }

    /**
     * Update permissions for a role, with action-level control.
     *
     * @param array<int, string> $accessRights
     * @param array<string, array{can_add?: bool, can_edit?: bool, can_delete?: bool}> $actionPermissions
     */
    public function updateRolePermissions(
        int $mainId,
        int $groupId,
        array $accessRights,
        array $actionPermissions = []
    ): void {
        // Sync module-level permissions
        $this->legacyPermissions->syncGroupPermissions($mainId, $groupId, $accessRights);

        // If action permissions provided, update them
        if (!empty($actionPermissions)) {
            $this->updateActionPermissions($mainId, $groupId, $actionPermissions);
        }

        // Clear cache
        $cacheKey = "{$mainId}:{$groupId}";
        unset($this->permissionCache[$cacheKey]);
        unset($this->actionPermissionCache[$cacheKey]);
    }

    /**
     * Update action-level permissions for specific modules.
     *
     * @param array<string, array{can_add?: bool, can_edit?: bool, can_delete?: bool}> $actionPermissions
     */
    private function updateActionPermissions(int $mainId, int $groupId, array $actionPermissions): void
    {
        $stmt = $this->db->pdo()->prepare(
            'UPDATE tblweb_permission
             SET ladd_action = :can_add,
                 ledit_action = :can_edit,
                 ldelete_action = :can_delete
             WHERE lmain_id = :main_id
               AND lgroup = :group_id
               AND lpageno = :page_id'
        );

        foreach ($actionPermissions as $moduleId => $actions) {
            // We need to find the page_id for this module - use the existing permission rows
            $pageStmt = $this->db->pdo()->prepare(
                'SELECT lpageno FROM tblweb_permission
                 WHERE lmain_id = :main_id AND lgroup = :group_id AND lstatus = 1'
            );
            $pageStmt->execute(['main_id' => $mainId, 'group_id' => $groupId]);
            $pageIds = $pageStmt->fetchAll(PDO::FETCH_COLUMN);

            foreach ($pageIds as $pageId) {
                $stmt->execute([
                    'can_add' => ($actions['can_add'] ?? true) ? 1 : 0,
                    'can_edit' => ($actions['can_edit'] ?? true) ? 1 : 0,
                    'can_delete' => ($actions['can_delete'] ?? true) ? 1 : 0,
                    'main_id' => $mainId,
                    'group_id' => $groupId,
                    'page_id' => $pageId,
                ]);
            }
        }
    }

    private function accountActionPermissionsColumnExists(): bool
    {
        if ($this->hasAccountActionPermissionsColumn !== null) {
            return $this->hasAccountActionPermissionsColumn;
        }

        $stmt = $this->db->pdo()->query(
            "SELECT COUNT(*)
             FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'tblaccount'
               AND COLUMN_NAME = 'laction_permissions'"
        );
        $this->hasAccountActionPermissionsColumn = (int) $stmt->fetchColumn() > 0;
        return $this->hasAccountActionPermissionsColumn;
    }

    /**
     * Log a permission change for audit trail.
     */
    public function logPermissionChange(
        int $mainId,
        int $groupId,
        string $action,
        string $changedBy,
        ?array $oldPermissions = null,
        ?array $newPermissions = null
    ): void {
        // Check if audit table exists, create if needed
        try {
            $this->db->pdo()->exec(
                'CREATE TABLE IF NOT EXISTS tblpermission_audit_log (
                    lid INT AUTO_INCREMENT PRIMARY KEY,
                    lmain_id INT NOT NULL,
                    lgroup_id INT NOT NULL,
                    laction VARCHAR(50) NOT NULL,
                    lchanged_by VARCHAR(255) NOT NULL,
                    lold_permissions TEXT,
                    lnew_permissions TEXT,
                    lcreated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                )'
            );
        } catch (\Throwable $e) {
            // Table may already exist or we can't create it - continue
        }

        try {
            $stmt = $this->db->pdo()->prepare(
                'INSERT INTO tblpermission_audit_log
                    (lmain_id, lgroup_id, laction, lchanged_by, lold_permissions, lnew_permissions)
                 VALUES
                    (:main_id, :group_id, :action, :changed_by, :old_permissions, :new_permissions)'
            );
            $stmt->execute([
                'main_id' => $mainId,
                'group_id' => $groupId,
                'action' => $action,
                'changed_by' => $changedBy,
                'old_permissions' => $oldPermissions !== null ? json_encode($oldPermissions) : null,
                'new_permissions' => $newPermissions !== null ? json_encode($newPermissions) : null,
            ]);
        } catch (\Throwable $e) {
            // Audit logging should not break the main flow
            error_log('Permission audit log failed: ' . $e->getMessage());
        }
    }

    /**
     * Initialize permissions for a newly created user based on their role.
     */
    public function initializeUserPermissions(int $mainId, int $userId, int $groupId): void
    {
        $rolePermissions = $this->getRoleDefaultPermissions($mainId, $groupId);

        // Older local databases may not have the optional laccess_rights column yet.
        if ($this->accountAccessRightsColumnExists()) {
            $stmt = $this->db->pdo()->prepare(
                'UPDATE tblaccount
                 SET laccess_rights = :access_rights
                 WHERE lid = :user_id'
            );
            $stmt->execute([
                'access_rights' => json_encode($rolePermissions),
                'user_id' => $userId,
            ]);
        }

        $this->logPermissionChange(
            $mainId,
            $groupId,
            'INIT_USER_PERMISSIONS',
            'system',
            null,
            $rolePermissions
        );
    }

    /**
     * Clear the permission cache (useful after updates).
     */
    public function clearCache(): void
    {
        $this->permissionCache = [];
        $this->actionPermissionCache = [];
    }

    private function accountAccessRightsColumnExists(): bool
    {
        if ($this->hasAccountAccessRightsColumn !== null) {
            return $this->hasAccountAccessRightsColumn;
        }

        $stmt = $this->db->pdo()->prepare(
            "SELECT COUNT(*)
             FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'tblaccount'
               AND COLUMN_NAME = 'laccess_rights'"
        );
        $stmt->execute();

        $this->hasAccountAccessRightsColumn = (int) $stmt->fetchColumn() > 0;
        return $this->hasAccountAccessRightsColumn;
    }

    private function isCompanyOwnerGroup(int $groupId): bool
    {
        return in_array($this->getCanonicalRoleName($groupId), ['owner', 'company owner'], true);
    }

    private function getCanonicalRoleName(int $groupId): string
    {
        if ($groupId <= 0) {
            return '';
        }

        $stmt = $this->db->pdo()->prepare(
            'SELECT LOWER(TRIM(COALESCE(ltype_name, \'\')))
             FROM tblusertype
             WHERE lid = :group_id
             LIMIT 1'
        );
        $stmt->execute(['group_id' => $groupId]);
        return (string) ($stmt->fetchColumn() ?: '');
    }

    /**
     * @return array<int, string>
     */
    private function getCoreRoleDefaultRights(int $groupId): array
    {
        return match ($this->getCanonicalRoleName($groupId)) {
            'sales agent', 'sales person', 'salesperson' => [
                'home',
                'sales-database-customer-database',
                'sales-transaction-sales-inquiry',
                'sales-transaction-sales-order',
                'sales-transaction-order-slip',
                'sales-transaction-invoice',
                'sales-transaction-product-promotions',
                'sales-reports-inquiry-report',
                'sales-reports-sales-report',
                'sales-reports-sales-development-report',
                'communication-productivity-calendar',
            ],
            'warehouse', 'warehouse staff', 'warehouse personnel' => [
                'home',
                'sales-reports-sales-report',
                'warehouse-inventory-product-database',
                'warehouse-inventory-stock-movement',
                'warehouse-inventory-stock-adjustment',
                'warehouse-inventory-inventory-audit',
                'warehouse-purchasing-purchase-request',
                'warehouse-purchasing-purchase-order',
                'warehouse-purchasing-receiving-stock',
                'warehouse-purchasing-return-to-supplier',
                'warehouse-reports-inventory-report',
                'warehouse-reports-reorder-report',
                'warehouse-reports-item-suggested-for-stock-report',
                'warehouse-reports-fast-slow-inventory-report',
                'warehouse-reports-incident-items-report',
                'warehouse-reports-incident-reports',
            ],
            'staff' => [
                'home',
                'sales-reports-sales-report',
            ],
            default => [],
        };
    }
}
