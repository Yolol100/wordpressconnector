// Domain-scoped authority for the signed, native connector.batch transport.
// No domain is executable until the staging feature flags, OAuth scopes,
// central site grant, exact local action grant and native Runner all agree.
export const MANAGEMENT_EXECUTION_SCOPE='sites:management-execution';
export const MANAGEMENT_EXECUTION_SENSITIVE_SCOPE='sites:management-sensitive';
export const MANAGEMENT_EXECUTION_SYSTEM_SCOPE='sites:management-system-updates';

export const MANAGEMENT_EXECUTION_DOMAINS=Object.freeze([
  Object.freeze({key:'content',label:'Content',prefixes:['post.','term.','menu.','comment.','meta.','portfolio.'],
    readScope:'sites:management:content:read',writeScope:'sites:management:content:write'}),
  Object.freeze({key:'media',label:'Media',prefixes:['media.'],
    readScope:'sites:management:media:read',writeScope:'sites:management:media:write'}),
  Object.freeze({key:'elementor',label:'Elementor and editor',prefixes:['elementor.','gutenberg.','site_editor.'],
    readScope:'sites:management:elementor:read',writeScope:'sites:management:elementor:write'}),
  Object.freeze({key:'acf',label:'ACF',prefixes:['acf.'],
    readScope:'sites:management:acf:read',writeScope:'sites:management:acf:write'}),
  Object.freeze({key:'seo',label:'SEO and translations',prefixes:['yoast.','gtranslate.'],
    readScope:'sites:management:seo:read',writeScope:'sites:management:seo:write'}),
  Object.freeze({key:'plugins',label:'Plugins and snippets',prefixes:['plugin.','code_snippets.','auto_image_attributes.','connector.update.'],
    readScope:'sites:management:plugins:read',writeScope:'sites:management:plugins:write'}),
  Object.freeze({key:'themes',label:'Themes and CSS',prefixes:['theme.','theme_mod.','custom_css.'],
    readScope:'sites:management:themes:read',writeScope:'sites:management:themes:write'}),
  Object.freeze({key:'woocommerce',label:'WooCommerce',prefixes:['woocommerce.'],
    readScope:'sites:management:woocommerce:read',writeScope:'sites:management:woocommerce:write'}),
  Object.freeze({key:'files',label:'Files',prefixes:['filesystem.'],
    readScope:'sites:management:files:read',writeScope:'sites:management:files:write'}),
  Object.freeze({key:'settings',label:'WordPress settings and maintenance',prefixes:[
    'connector.actions','connector.rest_catalog','connector.setup.inspect','connector.mutation_status','connector.discover',
    'site.identity.','option.','network_option.','optimizer.','maintenance.','cache.','rewrite.','cron.','system.','core.','wordpress.abilities','wordpress.ability.read'
  ],readScope:'sites:management:settings:read',writeScope:'sites:management:settings:write'}),
  Object.freeze({key:'users',label:'Users and multisite',prefixes:['user.','role.','multisite.'],
    readScope:'sites:management:users:read',writeScope:'sites:management:users:write'}),
]);

export const MANAGEMENT_EXECUTION_READ_SCOPES=Object.freeze([
  MANAGEMENT_EXECUTION_SCOPE,'sites:management-read',
  ...MANAGEMENT_EXECUTION_DOMAINS.map(x=>x.readScope),
]);
export const MANAGEMENT_EXECUTION_WRITE_SCOPES=Object.freeze([
  MANAGEMENT_EXECUTION_SCOPE,'sites:management-read','sites:management-write',
  ...MANAGEMENT_EXECUTION_DOMAINS.map(x=>x.writeScope),
]);
export const MANAGEMENT_EXECUTION_ALL_SCOPES=Object.freeze([...new Set([
  ...MANAGEMENT_EXECUTION_READ_SCOPES,...MANAGEMENT_EXECUTION_WRITE_SCOPES,
  MANAGEMENT_EXECUTION_SENSITIVE_SCOPE,MANAGEMENT_EXECUTION_SYSTEM_SCOPE,
])]);

export const MANAGEMENT_EXECUTION_CONTROL_ACTIONS=Object.freeze([
  'connector.batch','connector.read_batch','connector.rollback','connector.cleanup',
  'wordpress.ability.execute','wordpress.ability.execute_approved',
]);
const CONTROL_ACTIONS=new Set(MANAGEMENT_EXECUTION_CONTROL_ACTIONS);
const SENSITIVE_ACTIONS=new Set([
  'comment.get','comment.list','comment.trash','comment.update',
  'multisite.site.create','multisite.site.delete','multisite.site.list','multisite.site.update',
  'user.create','user.delete','user.get','user.list','user.update','user.force_password_reset',
  'woocommerce.customer.get','woocommerce.order.get','woocommerce.order.list','wordpress.ability.read',
]);
const SYSTEM_ACTIONS=new Set([
  'connector.update.apply','core.update','multisite.site.delete',
  'plugin.delete','plugin.install','plugin.install_package','plugin.update',
  'theme.delete','theme.install','theme.install_package','theme.update',
]);
const ACTION=/^[a-z0-9][a-z0-9._-]{1,159}$/;
const HEX=/^[a-f0-9]{64}$/;
const plain=v=>v!==null&&typeof v==='object'&&!Array.isArray(v)&&
  (Object.getPrototypeOf(v)===Object.prototype||Object.getPrototypeOf(v)===null);

export function managementDomainForAction(action){
  if(typeof action!=='string'||!ACTION.test(action)||CONTROL_ACTIONS.has(action))return null;
  return MANAGEMENT_EXECUTION_DOMAINS.find(domain=>domain.prefixes.some(prefix=>action.startsWith(prefix)))??null;
}
export function isSensitiveManagementAction(action){
  return typeof action==='string'&&SENSITIVE_ACTIONS.has(action);
}
export function isSystemManagementAction(action){
  return SYSTEM_ACTIONS.has(action)||/^(?:core|plugin|theme)\.(?:update|install|delete)(?:_|$)/.test(action);
}
export function managementScopesForOperations(domainKey,operations,mode){
  const domain=MANAGEMENT_EXECUTION_DOMAINS.find(x=>x.key===domainKey);
  if(!domain||!Array.isArray(operations)||!['preview','apply'].includes(mode))throw new Error('Unsupported management domain or mode');
  const scopes=[MANAGEMENT_EXECUTION_SCOPE,mode==='preview'?'sites:management-read':'sites:management-write',
    mode==='preview'?domain.readScope:domain.writeScope];
  if(operations.some(op=>isSensitiveManagementAction(op?.action)))scopes.push(MANAGEMENT_EXECUTION_SENSITIVE_SCOPE);
  if(operations.some(op=>isSystemManagementAction(op?.action)))scopes.push(MANAGEMENT_EXECUTION_SYSTEM_SCOPE);
  return [...new Set(scopes)];
}
export const MANAGEMENT_EXECUTION_PAYLOAD_DEPTH=59;
function validPayloadDepth(value,depth=1){
  if(value===null||typeof value!=='object')return true;
  if(depth>MANAGEMENT_EXECUTION_PAYLOAD_DEPTH)return false;
  return Object.values(value).every(child=>validPayloadDepth(child,depth+1));
}
export function validateManagementOperations(domainKey,operations,mode){
  const domain=MANAGEMENT_EXECUTION_DOMAINS.find(x=>x.key===domainKey);
  if(!domain||!Array.isArray(operations)||operations.length<1||operations.length>25||
    !['preview','apply'].includes(mode))throw new Error('Management batch must contain 1-25 operations for one domain');
  const normalized=[];
  for(const [index,op] of operations.entries()){
    if(!plain(op)||!Object.hasOwn(op,'action')||!Object.hasOwn(op,'payload')||
      Object.keys(op).some(k=>!['action','payload','expected_fingerprint','expected_state_token'].includes(k))||
      typeof op.action!=='string'||!ACTION.test(op.action)||CONTROL_ACTIONS.has(op.action)||
      managementDomainForAction(op.action)?.key!==domainKey||!plain(op.payload)){
      throw new Error('Unsupported or malformed management operation at index '+index);
    }
    if(!validPayloadDepth(op.payload))throw new Error('Management payload exceeds maximum nesting depth at index '+index);
    const item={action:op.action,payload:op.payload};
    if(op.expected_fingerprint!==undefined){
      if(typeof op.expected_fingerprint!=='string'||!HEX.test(op.expected_fingerprint))throw new Error('Invalid expected_fingerprint at index '+index);
      item.expected_fingerprint=op.expected_fingerprint;
    }
    if(op.expected_state_token!==undefined){
      if(typeof op.expected_state_token!=='string'||!HEX.test(op.expected_state_token))throw new Error('Invalid expected_state_token at index '+index);
      item.expected_state_token=op.expected_state_token;
    }
    normalized.push(item);
  }
  const bytes=new TextEncoder().encode(JSON.stringify({operations:normalized})).byteLength;
  if(bytes>262144)throw new Error('Management batch exceeds 256 KiB');
  return normalized;
}
export function validateManagementPreviewResult(domainKey,operations,data){
  const domain=MANAGEMENT_EXECUTION_DOMAINS.find(x=>x.key===domainKey);
  if(!domain||!plain(data)||Object.keys(data).length!==1||!Array.isArray(data.operations)||
    data.operations.length!==operations.length)return false;
  return data.operations.every((item,index)=>{
    const requested=operations[index];
    if(!plain(item)||item.action!==requested.action||typeof item.mutation!=='boolean'||
      typeof item.recovery_supported!=='boolean'||typeof item.readback_verified!=='boolean'||
      !Object.hasOwn(item,'expected_fingerprint')||
      (item.expected_fingerprint!==null&&(typeof item.expected_fingerprint!=='string'||!HEX.test(item.expected_fingerprint))))return false;
    return true;
  });
}
export function managementPreviewApplicable(domainKey,operations,data){
  if(!validateManagementPreviewResult(domainKey,operations,data))return false;
  return data.operations.every(item=>!item.mutation||
    (typeof item.expected_fingerprint==='string'&&HEX.test(item.expected_fingerprint)&&
      item.recovery_supported===true));
}
