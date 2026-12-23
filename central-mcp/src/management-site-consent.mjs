import {managementExplicitApprovalRequired} from '../staging-config.mjs';

// Fixed SQL fragments only: origin values are never interpolated into queries.
// The existing secondary site's write bit is insufficient without its exact
// individually approved live binding and signed local grant epoch.
export function managementWriteGrantedSql(env,origin){
 return managementExplicitApprovalRequired(env,origin)
  ? "(s.write_granted=1 AND s.manual_write_binding_epoch=b.id||':'||g.epoch)"
  : 's.write_granted=1';
}
