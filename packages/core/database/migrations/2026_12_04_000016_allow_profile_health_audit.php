<?php

declare(strict_types=1);

use Proxyma\Database\ProxymaMigration;
use Proxyma\Infrastructure\Database\PackageSchema;

return new class extends ProxymaMigration
{
    public function up(): void
    {
        $db = $this->db();
        $p = PackageSchema::prefix($this->db());
        $audit = PackageSchema::table('audit_events', $this->db());
        $db->statement("ALTER TABLE {$audit} DROP CONSTRAINT {$p}audit_events_entity_type_check,
            ADD CONSTRAINT {$p}audit_events_entity_type_check CHECK (entity_type IN
            ('endpoints','routes','route_profiles','targets','shared_route_grants','policy_heads','bindings','budgets','profile_health','route_health','route_target_health','target_health'))");
    }

    public function down(): void
    {
        $db = $this->db();
        $p = PackageSchema::prefix($this->db());
        $audit = PackageSchema::table('audit_events', $this->db());
        if ($db->table($audit)->where('entity_type', 'profile_health')->exists()) {
            throw new LogicException('Profile health audit history prevents rollback.');
        }
        $db->statement("ALTER TABLE {$audit} DROP CONSTRAINT {$p}audit_events_entity_type_check,
            ADD CONSTRAINT {$p}audit_events_entity_type_check CHECK (entity_type IN
            ('endpoints','routes','route_profiles','targets','shared_route_grants','policy_heads','bindings','budgets','route_health','route_target_health','target_health'))");
    }
};
