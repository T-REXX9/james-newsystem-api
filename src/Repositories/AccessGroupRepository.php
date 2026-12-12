<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database;
use App\Support\LegacyPermissionMapper;
use App\Support\ActionPermissionPolicy;
use PDO;

final class AccessGroupRepository
{
    private LegacyPermissionMapper $legacyPermissions;
    private const SALES_AGENT_NAME = 'Sales Agent';
    private const WAREHOUSE_PERSONNEL_NAME = 'Warehouse Personnel';
    private const COMPANY_OWNER_NAME = 'Company Owner';

    public function __construct(private readonly Database $db)
    {
        $this->legacyPermissions = new LegacyPermissionMapper($db->pdo());
    }

    public function listGroups(int $mainId): array
    {
        $this->consolidateSalesPersonIntoSalesAgent($mainId);
        $this->ensureCoreAccessGroups($mainId);

        $stmt = $this->db->pdo()->prepare(
            'SELECT
                CAST(ut.lid AS CHAR) AS id,
                CAST(COALESCE(NULLIF(ut.lmain_id, 0), :main_id_select) AS SIGNED) AS main_id,
                COALESCE(ut.ltype_name, \'\') AS name,
                COALESCE(ut.ldesc, \'\') AS description,
                ag.access_rights AS access_rights,
                ag.action_permissions AS action_permissions
             FROM tblusertype ut
             LEFT JOIN access_groups ag ON ag.id = ut.lid AND ag.main_id = :main_id_join_group
             LEFT JOIN tblaccount a
               ON a.ltype = ut.lid
              AND a.lmother_id = :main_id_join_account
              AND a.lstatus = 1
             LEFT JOIN tblweb_permission wp
               ON wp.lgroup = ut.lid
              AND wp.lmain_id = :main_id_join_wp
             WHERE ut.lid != 7
               AND (
                 ut.lmain_id = :main_id_where
                 OR COALESCE(ut.lmain_id, 0) = 0
                 OR a.lid IS NOT NULL
                 OR wp.lpageno IS NOT NULL
               )
               AND LOWER(TRIM(COALESCE(ut.ltype_name, \'\'))) NOT IN (\'sales person\', \'salesperson\')
             GROUP BY ut.lid, ag.access_rights, ag.action_permissions
             ORDER BY ut.ltype_name ASC, ut.lid ASC'
        );
        $stmt->bindValue('main_id_select', $mainId, PDO::PARAM_INT);
        $stmt->bindValue('main_id_join_account', $mainId, PDO::PARAM_INT);
        $stmt->bindValue('main_id_join_group', $mainId, PDO::PARAM_INT);
        $stmt->bindValue('main_id_join_wp', $mainId, PDO::PARAM_INT);
        $stmt->bindValue('main_id_where', $mainId, PDO::PARAM_INT);
        $stmt->execute();

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return array_map(fn (array $row): array => $this->normalizeGroupRow($mainId, $row), $rows);
    }

    public function getGroupById(int $mainId, int $groupId): ?array
    {
        $this->consolidateSalesPersonIntoSalesAgent($mainId);

        $stmt = $this->db->pdo()->prepare(
            'SELECT
                CAST(ut.lid AS CHAR) AS id,
                CAST(COALESCE(NULLIF(ut.lmain_id, 0), :main_id_select) AS SIGNED) AS main_id,
                COALESCE(ut.ltype_name, \'\') AS name,
                COALESCE(ut.ldesc, \'\') AS description,
                ag.access_rights AS access_rights,
                ag.action_permissions AS action_permissions
             FROM tblusertype ut
             LEFT JOIN access_groups ag ON ag.id = ut.lid AND ag.main_id = :main_id_join_group
             WHERE ut.lid = :group_id
               AND (
                 ut.lmain_id = :main_id_where
                 OR COALESCE(ut.lmain_id, 0) = 0
                 OR EXISTS (
                   SELECT 1
                   FROM tblaccount a
                   WHERE a.ltype = ut.lid
                     AND a.lmother_id = :main_id_account
                     AND a.lstatus = 1
                 )
                 OR EXISTS (
                   SELECT 1
                   FROM tblweb_permission wp
                   WHERE wp.lgroup = ut.lid
                     AND wp.lmain_id = :main_id_wp
                 )
               )
             LIMIT 1'
        );
        $stmt->bindValue('main_id_select', $mainId, PDO::PARAM_INT);
        $stmt->bindValue('main_id_join_group', $mainId, PDO::PARAM_INT);
        $stmt->bindValue('main_id_where', $mainId, PDO::PARAM_INT);
        $stmt->bindValue('main_id_account', $mainId, PDO::PARAM_INT);
        $stmt->bindValue('main_id_wp', $mainId, PDO::PARAM_INT);
        $stmt->bindValue('group_id', $groupId, PDO::PARAM_INT);
        $stmt->execute();

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->normalizeGroupRow($mainId, $row) : null;
    }

    public function createGroup(int $mainId, array $data): array
    {
        $name = $this->canonicalizeRoleName((string) ($data['name'] ?? ''));
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO tblusertype (ltype_name, ldesc, lmain_id, ldefault)
             VALUES (:name, :description, :main_id, 0)'
        );
        $stmt->execute([
            'name' => $name,
            'description' => trim((string) ($data['description'] ?? '')),
            'main_id' => $mainId,
        ]);

        $groupId = (int) $this->db->pdo()->lastInsertId();
        $rights = $this->sanitizeAccessRights($data['access_rights'] ?? []);
        $this->storeGroupAccessRights($mainId, $groupId, $rights, $data['action_permissions'] ?? []);

        return $this->getGroupById($mainId, $groupId) ?? [
            'id' => (string) $groupId,
            'main_id' => $mainId,
            'name' => $name,
            'description' => trim((string) ($data['description'] ?? '')),
            'access_rights' => $rights,
            'assigned_staff_count' => 0,
        ];
    }

    public function updateGroup(int $mainId, int $groupId, array $data): ?array
    {
        $existing = $this->getGroupById($mainId, $groupId);
        if ($existing === null) {
            return null;
        }

        $updates = [];
        $params = [
            'main_id' => $mainId,
            'group_id' => $groupId,
        ];

        if (array_key_exists('name', $data)) {
            $updates[] = 'ltype_name = :name';
            $params['name'] = $this->canonicalizeRoleName((string) $data['name']);
        }

        if (array_key_exists('description', $data)) {
            $updates[] = 'ldesc = :description';
            $params['description'] = trim((string) ($data['description'] ?? ''));
        }

        if ($updates !== []) {
            $stmt = $this->db->pdo()->prepare(
                sprintf(
                    'UPDATE tblusertype SET %s WHERE lid = :group_id AND lmain_id = :main_id LIMIT 1',
                    implode(', ', $updates)
                )
            );
            foreach ($params as $key => $value) {
                $type = is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR;
                $stmt->bindValue($key, $value, $type);
            }
            $stmt->execute();
        }

        if (array_key_exists('access_rights', $data)) {
            $this->storeGroupAccessRights($mainId, $groupId, $this->sanitizeAccessRights($data['access_rights']), $data['action_permissions'] ?? null);
        } elseif (array_key_exists('action_permissions', $data)) {
            $this->storeGroupActionPermissions($mainId, $groupId, $data['action_permissions']);
        }

        return $this->getGroupById($mainId, $groupId);
    }

    public function deleteGroup(int $mainId, int $groupId): bool
    {
        $deletePerms = $this->db->pdo()->prepare(
            'DELETE FROM tblweb_permission WHERE lmain_id = :main_id AND lgroup = :group_id'
        );
        $deletePerms->execute([
            'main_id' => $mainId,
            'group_id' => $groupId,
        ]);

        $deleteGroup = $this->db->pdo()->prepare(
            'DELETE FROM tblusertype WHERE lid = :group_id AND lmain_id = :main_id LIMIT 1'
        );
        $deleteGroup->execute([
            'group_id' => $groupId,
            'main_id' => $mainId,
        ]);

        return $deleteGroup->rowCount() > 0;
    }

    public function countAssignedStaff(int $mainId, int $groupId): int
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT COUNT(*)
             FROM tblaccount
             WHERE lmother_id = :main_id
               AND lstatus = 1
               AND ltype = :group_id'
        );
        $stmt->bindValue('main_id', $mainId, PDO::PARAM_INT);
        $stmt->bindValue('group_id', $groupId, PDO::PARAM_INT);
        $stmt->execute();

        return (int) ($stmt->fetchColumn() ?: 0);
    }

    private function normalizeGroupRow(int $mainId, array $row): array
    {
        $groupId = (int) ($row['id'] ?? 0);

        $name = $this->canonicalizeRoleName((string) ($row['name'] ?? ''));

        return [
            'id' => (string) $groupId,
            'main_id' => isset($row['main_id']) ? (int) $row['main_id'] : $mainId,
            'name' => $name,
            'description' => trim((string) ($row['description'] ?? '')),
            'access_rights' => $this->isCompanyOwnerName((string) ($row['name'] ?? ''))
                ? ['*']
                : (array_key_exists('access_rights', $row) && $row['access_rights'] !== null
                    ? $this->decodeAccessRights($row['access_rights'])
                    : $this->legacyPermissions->getAccessRightsForGroup($mainId, $groupId)),
            'action_permissions' => ActionPermissionPolicy::normalizePagePermissions(
                $this->decodeActionPermissions($row['action_permissions'] ?? null)
            ),
            'created_at' => '',
            'assigned_staff_count' => $this->countAssignedStaff($mainId, $groupId),
            // Core roles are recreated by ensureCoreAccessGroups() on every list.
            'is_core' => $this->isCoreAccessGroupName($name),
        ];
    }

    private function storeGroupAccessRights(int $mainId, int $groupId, array $rights, mixed $actionPermissions = null): void
    {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO access_groups (id, main_id, name, description, access_rights, action_permissions)
             SELECT ut.lid, :main_id, ut.ltype_name, ut.ldesc, :access_rights, :action_permissions
             FROM tblusertype ut WHERE ut.lid = :group_id
             ON DUPLICATE KEY UPDATE access_rights = VALUES(access_rights), action_permissions = COALESCE(VALUES(action_permissions), action_permissions)'
        );
        $stmt->execute([
            'main_id' => $mainId,
            'group_id' => $groupId,
            'access_rights' => json_encode(array_values($rights)),
            'action_permissions' => $actionPermissions === null ? null : json_encode(ActionPermissionPolicy::normalizePagePermissions(is_array($actionPermissions) ? $actionPermissions : [])),
        ]);
        $this->legacyPermissions->syncGroupPermissions($mainId, $groupId, $rights);
    }

    private function storeGroupActionPermissions(int $mainId, int $groupId, mixed $actionPermissions): void
    {
        $stmt = $this->db->pdo()->prepare(
            'UPDATE access_groups SET action_permissions = :action_permissions WHERE id = :group_id AND main_id = :main_id LIMIT 1'
        );
        $stmt->execute([
            'action_permissions' => json_encode(ActionPermissionPolicy::normalizePagePermissions(is_array($actionPermissions) ? $actionPermissions : [])),
            'group_id' => $groupId,
            'main_id' => $mainId,
        ]);
    }

    private function decodeActionPermissions(mixed $value): array
    {
        if (is_array($value)) return $value;
        if (!is_string($value) || trim($value) === '') return [];
        $decoded = json_decode($value, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function decodeAccessRights(mixed $value): array
    {
        if (is_array($value)) return $this->sanitizeAccessRights($value);
        if (!is_string($value) || trim($value) === '') return [];
        $decoded = json_decode($value, true);
        return is_array($decoded) ? $this->sanitizeAccessRights($decoded) : [];
    }

    public function isCoreAccessGroup(int $mainId, int $groupId): bool
    {
        $group = $this->getGroupById($mainId, $groupId);
        if ($group === null) {
            return false;
        }

        return $this->isCoreAccessGroupName((string) ($group['name'] ?? ''));
    }

    public function isCoreAccessGroupName(string $name): bool
    {
        $canonical = $this->canonicalizeRoleName($name);
        return in_array($canonical, [
            self::COMPANY_OWNER_NAME,
            self::SALES_AGENT_NAME,
            self::WAREHOUSE_PERSONNEL_NAME,
        ], true);
    }

    /**
     * @return array<int, string>
     */
    private function sanitizeAccessRights(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, static fn (mixed $item): bool => is_string($item) && trim($item) !== ''));
    }

    private function canonicalizeRoleName(string $name): string
    {
        if ($this->isSalesPersonName($name)) {
            return self::SALES_AGENT_NAME;
        }

        $normalized = strtolower(trim(preg_replace('/\s+/', ' ', $name)));
        if (in_array($normalized, ['warehouse', 'warehouse staff', 'warehouse personnel'], true)) {
            return self::WAREHOUSE_PERSONNEL_NAME;
        }
        if (in_array($normalized, ['owner', 'company owner'], true)) {
            return self::COMPANY_OWNER_NAME;
        }

        return trim($name);
    }

    private function isSalesPersonName(string $name): bool
    {
        $normalized = strtolower(trim(preg_replace('/\s+/', ' ', $name)));
        return $normalized === 'sales person' || $normalized === 'salesperson';
    }

    private function isSalesAgentName(string $name): bool
    {
        return strtolower(trim(preg_replace('/\s+/', ' ', $name))) === 'sales agent';
    }

    private function isCompanyOwnerName(string $name): bool
    {
        return in_array(strtolower(trim(preg_replace('/\s+/', ' ', $name))), ['owner', 'company owner'], true);
    }

    private function findOrCreateAccessGroup(int $mainId, string $name, string $description, array $rights): int
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT CAST(lid AS SIGNED)
             FROM tblusertype
             WHERE LOWER(TRIM(COALESCE(ltype_name, \'\'))) = LOWER(TRIM(:name))
               AND (lmain_id = :main_id OR COALESCE(lmain_id, 0) = 0)
             ORDER BY CASE WHEN lmain_id = :main_id_order THEN 0 ELSE 1 END, lid ASC
             LIMIT 1'
        );
        $stmt->bindValue('name', $name, PDO::PARAM_STR);
        $stmt->bindValue('main_id', $mainId, PDO::PARAM_INT);
        $stmt->bindValue('main_id_order', $mainId, PDO::PARAM_INT);
        $stmt->execute();
        $existing = (int) ($stmt->fetchColumn() ?: 0);

        if ($existing > 0) {
            $currentRights = $this->legacyPermissions->getAccessRightsForGroup($mainId, $existing);
            if (!$this->isCompanyOwnerName($name) && count(array_diff($currentRights, ['home'])) === 0) {
                $this->legacyPermissions->syncGroupPermissions($mainId, $existing, $rights);
            }
            return $existing;
        }

        $insertStmt = $this->db->pdo()->prepare(
            'INSERT INTO tblusertype (ltype_name, ldesc, lmain_id, ldefault)
             VALUES (:name, :description, :main_id, 0)'
        );
        $insertStmt->execute([
            'name' => $name,
            'description' => $description,
            'main_id' => $mainId,
        ]);

        $groupId = (int) $this->db->pdo()->lastInsertId();
        $this->legacyPermissions->syncGroupPermissions($mainId, $groupId, $rights);

        return $groupId;
    }

    private function ensureCoreAccessGroups(int $mainId): void
    {
        $this->findOrCreateAccessGroup($mainId, self::SALES_AGENT_NAME, 'Sales staff access for inquiries, orders, customers, calls, and sales reports.', [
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
        ]);

        $this->findOrCreateAccessGroup($mainId, self::WAREHOUSE_PERSONNEL_NAME, 'Warehouse access for inventory, stock movement, purchasing, receiving, and warehouse reports.', [
            'home',
            'sales-reports-sales-report',
            'warehouse-inventory-product-database',
            'warehouse-inventory-stock-movement',
            'warehouse-inventory-transfer-stock',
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
        ]);

        $this->findOrCreateAccessGroup($mainId, self::COMPANY_OWNER_NAME, 'Reserved owner-level account with full system access.', ['*']);
    }

    private function consolidateSalesPersonIntoSalesAgent(int $mainId): void
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT CAST(lid AS SIGNED) AS id,
                    CAST(COALESCE(lmain_id, 0) AS SIGNED) AS main_id,
                    COALESCE(ltype_name, \'\') AS name
               FROM tblusertype
              WHERE lmain_id = :main_id OR COALESCE(lmain_id, 0) = 0'
        );
        $stmt->bindValue('main_id', $mainId, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $targetGroupId = 0;
        foreach ($rows as $row) {
            if (!$this->isSalesAgentName((string) ($row['name'] ?? ''))) {
                continue;
            }

            $candidateId = (int) ($row['id'] ?? 0);
            $candidateMainId = (int) ($row['main_id'] ?? 0);
            if ($candidateId <= 0) {
                continue;
            }

            if ($candidateMainId === $mainId) {
                $targetGroupId = $candidateId;
                break;
            }

            if ($targetGroupId === 0) {
                $targetGroupId = $candidateId;
            }
        }

        if ($targetGroupId === 0) {
            $insertStmt = $this->db->pdo()->prepare(
                'INSERT INTO tblusertype (ltype_name, ldesc, lmain_id, ldefault)
                 VALUES (:name, \'\', :main_id, 0)'
            );
            $insertStmt->execute([
                'name' => self::SALES_AGENT_NAME,
                'main_id' => $mainId,
            ]);
            $targetGroupId = (int) $this->db->pdo()->lastInsertId();
        }

        $mergedRights = $this->legacyPermissions->getAccessRightsForGroup($mainId, $targetGroupId);

        foreach ($rows as $row) {
            $sourceGroupId = (int) ($row['id'] ?? 0);
            if ($sourceGroupId <= 0 || $sourceGroupId === $targetGroupId) {
                continue;
            }

            if (!$this->isSalesPersonName((string) ($row['name'] ?? ''))) {
                continue;
            }

            $sourceRights = $this->legacyPermissions->getAccessRightsForGroup($mainId, $sourceGroupId);
            $mergedRights = array_values(array_unique(array_merge($mergedRights, $sourceRights)));

            $reassignAccounts = $this->db->pdo()->prepare(
                'UPDATE tblaccount
                    SET ltype = :target_group_id
                  WHERE lmother_id = :main_id
                    AND lstatus = 1
                    AND ltype = :source_group_id'
            );
            $reassignAccounts->execute([
                'target_group_id' => $targetGroupId,
                'main_id' => $mainId,
                'source_group_id' => $sourceGroupId,
            ]);

            $deleteSourcePermissions = $this->db->pdo()->prepare(
                'DELETE FROM tblweb_permission
                  WHERE lmain_id = :main_id
                    AND lgroup = :source_group_id'
            );
            $deleteSourcePermissions->execute([
                'main_id' => $mainId,
                'source_group_id' => $sourceGroupId,
            ]);
        }

        $this->legacyPermissions->syncGroupPermissions($mainId, $targetGroupId, $mergedRights);
    }
}
