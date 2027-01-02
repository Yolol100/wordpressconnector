import {managementExecutionTargets,managementExplicitApprovalRequired} from '../staging-config.mjs';

// Fixed SQL fragments only: origin values are never interpolated into queries.
// The existing secondary site's write bit is insufficient without its exact
// individually approved live binding and signed local grant epoch.
export function managementWriteGrantedSql(env,origin){
 return managementExplicitApprovalRequired(env,origin)
  ? "(s.write_granted=1 AND s.manual_write_binding_epoch=b.id||':'||g.epoch)"
  : 's.write_granted=1';
}

// A canonical URL is only a candidate. An origin not already explicitly
// configured must have the exact independent operator-approved current pin.
// Keep this guard in every queue SQL statement even on older registry views.
// The surrounding queries all use the fixed outbound binding alias b.
export function managementOriginProofSql(env,origin){
 const targets=managementExecutionTargets(env);
 if(targets&&(targets.primary===origin||targets.additional.includes(origin)))return '1=1';
 return 'EXISTS(SELECT 1 FROM outbound_site_pins p WHERE p.tenant_id=b.tenant_id AND p.origin=b.origin AND p.public_key=b.public_key AND p.active=1)';
}
