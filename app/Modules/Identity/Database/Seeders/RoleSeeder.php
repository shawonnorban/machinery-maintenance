<?php

declare(strict_types=1);

namespace App\Modules\Identity\Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * The seeded role matrix: SRS 5.1 and 5.3.
 *
 * These are platform roles (company_id null, is_system true). A tenant clones
 * one to customize it; the seeded rows are never editable.
 *
 * Rules asserted by RoleMatrixTest:
 *   1. Every permission is granted to at least one role, or it is dead code.
 *   2. VIEWER and AUDITOR hold no write permission.
 *   3. No role references a permission outside the catalog.
 */
class RoleSeeder extends Seeder
{
    /** Actions that constitute a write. VIEWER and AUDITOR may hold none. */
    public const WRITE_ACTIONS = [
        'create', 'update', 'delete', 'restore', 'approve', 'reject',
        'assign', 'verify', 'close', 'cancel', 'manage', 'issue',
        'receive', 'return', 'reserve', 'dispatch', 'reverse', 'reopen',
        'start', 'complete', 'acknowledge', 'repair', 'activate',
        'publish', 'reschedule', 'skip', 'reset', 'regenerate', 'import',
    ];

    /**
     * @return array<string, array{name: string, scope: string, permissions: list<string>|string}>
     */
    public static function matrix(): array
    {
        $all = PermissionSeeder::allCodes();

        $readOnly = array_values(array_filter(
            $all,
            fn (string $c) => str_ends_with($c, '.view') || str_ends_with($c, '.view_any'),
        ));

        $technician = [
            'asset.asset.view_any', 'asset.asset.view',
            'maintenance.schedule.view_any',
            'meter.reading.view_any', 'meter.reading.create',
            'work_order.work_order.view_any', 'work_order.work_order.view',
            'work_order.work_order.start', 'work_order.work_order.complete',
            'work_order.labor.manage', 'work_order.part.request',
            'breakdown.breakdown.view_any', 'breakdown.breakdown.view',
            // Deliberately no `.create` — reporting is Line Chief's job now
            // (a floor supervisor is the one standing next to the machine
            // when it stops), not the repair technician's. A technician
            // still self-claims repair work straight off an acknowledged
            // report via `.repair` below; they just don't originate one.
            // Also no `.acknowledge` (moved to Engineer/Manager only,
            // SRS 15's extended sign-off chain) — acknowledging is now the
            // same click that raises the work order and rosters the line,
            // a decision the factory wants a level above the technician.
            'breakdown.breakdown.repair',
            'inventory.part.view_any', 'inventory.stock.view',
        ];

        // Reports a breakdown when they spot one; never repairs it themselves.
        // Deliberately narrower than $technician — no acknowledge/repair
        // permissions, and `BreakdownScopeGuard` restricts *which* machines
        // they may even report against to their own line/department. Holds
        // `.verify` on its own (not inherited by Engineer/Manager) — the
        // Line Chief who owns this line is the one who confirms a repair
        // actually holds, before it goes to the Engineer/Manager for final
        // approval.
        $lineChief = [
            'asset.asset.view_any', 'asset.asset.view',
            'breakdown.breakdown.view_any', 'breakdown.breakdown.view',
            'breakdown.breakdown.create',
            'breakdown.breakdown.verify',
            'work_order.work_order.view_any', 'work_order.work_order.view',
            'dashboard.maintenance.view',
        ];

        $engineer = array_merge($technician, [
            'asset.asset.create', 'asset.asset.update', 'asset.status.update',
            'asset.document.manage', 'asset.transfer.create',
            'maintenance.plan.view_any', 'maintenance.plan.create',
            'maintenance.plan.update', 'maintenance.plan.activate',
            'maintenance.template.view_any', 'maintenance.template.create',
            'maintenance.template.update', 'maintenance.template.publish',
            'maintenance.schedule.reschedule',
            // A skip is a compliance exception, but deciding one is squarely a
            // maintenance decision: without this the role could not run its
            // own schedule.
            'maintenance.schedule.skip',
            'meter.meter.manage',
            'work_order.work_order.create', 'work_order.work_order.update',
            'work_order.work_order.assign', 'work_order.work_order.verify',
            'work_order.cost.view',
            // Re-added here (not just inherited) — engineers and above keep
            // the ability to report a breakdown themselves; only the plain
            // `$technician` tier lost it.
            'breakdown.breakdown.create',
            // Also re-added rather than inherited: acknowledge moved off
            // `$technician` entirely (see its own comment there), so an
            // Engineer/Manager needs it explicitly here, not via the merge.
            'breakdown.breakdown.acknowledge',
            'breakdown.breakdown.assign', 'breakdown.breakdown.close',
            'inventory.reservation.manage',
            'cost.entry.view',
            'dashboard.maintenance.view',
            'report.report.view',
        ]);

        $maintenanceManager = array_merge($engineer, [
            'work_order.work_order.close', 'work_order.work_order.cancel',
            'maintenance.plan.delete',
            'cost.entry.create',
            'technician.technician.manage', 'technician.performance.view',
            'admin.team.manage',
            'approval.request.approve', 'approval.request.reject',
            'report.report.export',
            'dashboard.management.view',
            'vendor.vendor.view_any',
            'asset.financial.view',
        ]);

        $storekeeper = [
            'asset.asset.view_any', 'asset.asset.view',
            'inventory.part.view_any', 'inventory.stock.view',
            'inventory.stock.receive', 'inventory.stock.issue',
            'inventory.stock.return', 'inventory.reservation.manage',
            'inventory.transfer.receive',
            'work_order.work_order.view_any', 'work_order.work_order.view',
            'dashboard.store.view',
        ];

        $storeManager = array_merge($storekeeper, [
            'inventory.part.create', 'inventory.part.update',
            'inventory.adjustment.create',
            'inventory.transfer.create', 'inventory.transfer.approve',
            'inventory.transfer.dispatch',
            'vendor.vendor.view_any', 'vendor.vendor.create', 'vendor.vendor.update',
            'cost.entry.view',
            'report.report.view', 'report.report.export',
            'import.job.create', 'export.job.create',
        ]);

        $factoryManager = array_merge($maintenanceManager, [
            'asset.transfer.approve', 'asset.transfer.receive',
            // Undoing a posted cost changes a figure somebody has already
            // reported, so it sits with the person who signs off high-cost
            // work rather than with whoever entered it.
            'cost.entry.reverse',
            'asset.asset.delete',
            'work_order.work_order.reopen',
            'inventory.adjustment.create',
            'settings.factory.manage', 'settings.calendar.manage',
            'masterdata.manage', 'custom_field.definition.manage',
            'dashboard.store.view',
            'vendor.warranty.manage', 'vendor.contract.manage',
        ]);

        $factoryAdmin = array_merge($factoryManager, [
            'admin.user.manage', 'admin.role.manage',
            'inventory.part.create', 'inventory.part.update',
            'inventory.stock.receive', 'inventory.stock.issue',
            'inventory.stock.return',
            'inventory.transfer.create', 'inventory.transfer.approve',
            'inventory.transfer.dispatch', 'inventory.transfer.receive',
            'import.job.create', 'export.job.create',
            'meter.meter.reset',
            'audit.log.view',
        ]);

        $companyAdmin = array_values(array_diff($all, [
            'billing.subscription.manage',
            'billing.payment.manage',
        ]));

        return [
            'PLATFORM_SUPER_ADMIN' => [
                'name' => 'Platform Super Admin',
                'scope' => 'PLATFORM',
                // No tenant data access by default; access requires an audited
                // support grant (SRS 5.4).
                'permissions' => [],
            ],
            'COMPANY_OWNER' => [
                'name' => 'Company Owner',
                'scope' => 'COMPANY',
                'permissions' => $all,
            ],
            'COMPANY_ADMIN' => [
                'name' => 'Company Admin',
                'scope' => 'COMPANY',
                'permissions' => $companyAdmin,
            ],
            'FACTORY_ADMIN' => [
                'name' => 'Factory Admin',
                'scope' => 'FACTORY',
                'permissions' => $factoryAdmin,
            ],
            'FACTORY_MANAGER' => [
                'name' => 'Factory Manager',
                'scope' => 'FACTORY',
                'permissions' => $factoryManager,
            ],
            'MAINTENANCE_MANAGER' => [
                'name' => 'Maintenance Manager',
                'scope' => 'FACTORY',
                'permissions' => $maintenanceManager,
            ],
            'MAINTENANCE_ENGINEER' => [
                'name' => 'Maintenance Engineer',
                'scope' => 'FACTORY',
                'permissions' => $engineer,
            ],
            'TECHNICIAN' => [
                'name' => 'Technician',
                'scope' => 'FACTORY',
                'permissions' => $technician,
            ],
            'LINE_CHIEF' => [
                'name' => 'Line Chief',
                'scope' => 'FACTORY',
                'permissions' => $lineChief,
            ],
            'STORE_MANAGER' => [
                'name' => 'Store Manager',
                'scope' => 'FACTORY',
                'permissions' => $storeManager,
            ],
            'STOREKEEPER' => [
                'name' => 'Storekeeper',
                'scope' => 'FACTORY',
                'permissions' => $storekeeper,
            ],
            'VIEWER' => [
                'name' => 'Viewer',
                'scope' => 'FACTORY',
                'permissions' => $readOnly,
            ],
            'AUDITOR' => [
                'name' => 'Auditor',
                'scope' => 'COMPANY',
                'permissions' => array_values(array_unique(
                    array_merge($readOnly, ['audit.log.view']),
                )),
            ],
        ];
    }

    public function run(): void
    {
        // As with PermissionSeeder: Spatie's `name` is the machine code
        // (its own uniqueness key), the human-readable label goes in
        // `description`.
        $permissionIds = Permission::pluck('id', 'name');

        foreach (self::matrix() as $code => $definition) {
            $role = Role::updateOrCreate(
                ['company_id' => null, 'name' => $code, 'guard_name' => 'web'],
                [
                    'description' => $definition['name'],
                    'scope' => $definition['scope'],
                    'is_system' => true,
                ],
            );

            $ids = [];

            foreach ($definition['permissions'] as $permissionCode) {
                if (isset($permissionIds[$permissionCode])) {
                    $ids[] = $permissionIds[$permissionCode];
                }
            }

            $role->permissions()->sync(array_unique($ids));
        }
    }
}
