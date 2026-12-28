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
  Object.freeze({key:'themes',label:'Themes and CSS',prefixes:['theme.','theme_mod.','custom_css.','widget.'],
    readScope:'sites:management:themes:read',writeScope:'sites:management:themes:write'}),
  Object.freeze({key:'woocommerce',label:'WooCommerce',prefixes:['woocommerce.','shop.'],
    readScope:'sites:management:woocommerce:read',writeScope:'sites:management:woocommerce:write'}),
  Object.freeze({key:'files',label:'Files',prefixes:['filesystem.'],
    readScope:'sites:management:files:read',writeScope:'sites:management:files:write'}),
  Object.freeze({key:'settings',label:'WordPress settings and maintenance',prefixes:[
    'connector.actions','connector.rest_catalog','connector.setup.inspect','connector.mutation_status','connector.discover','settings.',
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
// Exact canonical catalog mapping. Prefixes describe domains but grant no action by themselves.
export const MANAGEMENT_EXECUTION_ACTION_DOMAIN_ENTRIES=Object.freeze([
  Object.freeze(['acf.delete','acf']),
  Object.freeze(['acf.field_groups','acf']),
  Object.freeze(['acf.get','acf']),
  Object.freeze(['acf.portfolio_stats_update','acf']),
  Object.freeze(['acf.schema.ensure_text_fields','acf']),
  Object.freeze(['acf.schema.remove_text_fields','acf']),
  Object.freeze(['acf.schema.ensure_fields','acf']),
  Object.freeze(['acf.schema.remove_fields','acf']),
  Object.freeze(['acf.schema.create_field_group','acf']),
  Object.freeze(['acf.schema.delete_field_group','acf']),
  Object.freeze(['acf.update','acf']),
  Object.freeze(['auto_image_attributes.inspect','plugins']),
  Object.freeze(['auto_image_attributes.update','plugins']),
  Object.freeze(['cache.flush','settings']),
  Object.freeze(['comment.get','content']),
  Object.freeze(['comment.list','content']),
  Object.freeze(['comment.trash','content']),
  Object.freeze(['comment.update','content']),
  Object.freeze(['code_snippets.catalog_only.inspect','plugins']),
  Object.freeze(['code_snippets.catalog_only.ensure','plugins']),
  Object.freeze(['code_snippets.catalog_only.undo','plugins']),
  Object.freeze(['code_snippets.patch','plugins']),
  Object.freeze(['code_snippets.restore_code','plugins']),
  Object.freeze(['connector.actions','settings']),
  Object.freeze(['connector.setup.inspect','settings']),
  Object.freeze(['connector.rest_catalog','settings']),
  Object.freeze(['connector.mutation_status','settings']),
  Object.freeze(['connector.discover','settings']),
  Object.freeze(['connector.update.check','plugins']),
  Object.freeze(['connector.update.apply','plugins']),
  Object.freeze(['core.check_updates','settings']),
  Object.freeze(['core.update','settings']),
  Object.freeze(['custom_css.inspect','themes']),
  Object.freeze(['comment.inspect','content']),
  Object.freeze(['comment.moderate','content']),
  Object.freeze(['core.inspect','settings']),
  Object.freeze(['menu.inspect','content']),
  Object.freeze(['menu.item_delete','content']),
  Object.freeze(['menu.item_restore','content']),
  Object.freeze(['maintenance.cleanup','settings']),
  Object.freeze(['plugin.inspect','plugins']),
  Object.freeze(['settings.inspect','settings']),
  Object.freeze(['settings.update','settings']),
  Object.freeze(['shop.inspect','woocommerce']),
  Object.freeze(['shop.order_update','woocommerce']),
  Object.freeze(['shop.coupon','woocommerce']),
  Object.freeze(['term.inspect','content']),
  Object.freeze(['term.delete_restore','content']),
  Object.freeze(['theme.inspect','themes']),
  Object.freeze(['theme.activate','themes']),
  Object.freeze(['user.inspect','users']),
  Object.freeze(['widget.inspect','themes']),
  Object.freeze(['widget.update','themes']),
  Object.freeze(['widget.instance','themes']),
  Object.freeze(['custom_css.update','themes']),
  Object.freeze(['custom_css.patch','themes']),
  Object.freeze(['cron.delete','settings']),
  Object.freeze(['cron.list','settings']),
  Object.freeze(['cron.run','settings']),
  Object.freeze(['cron.schedule','settings']),
  Object.freeze(['elementor.capabilities','elementor']),
  Object.freeze(['elementor.create_document','elementor']),
  Object.freeze(['elementor.form_capabilities','elementor']),
  Object.freeze(['elementor.form_inspect','elementor']),
  Object.freeze(['elementor.form_upsert','elementor']),
  Object.freeze(['elementor.header_links.inspect','elementor']),
  Object.freeze(['elementor.header_links.replace','elementor']),
  Object.freeze(['elementor.inspect','elementor']),
  Object.freeze(['elementor.inventory','elementor']),
  Object.freeze(['elementor.patch_element','elementor']),
  Object.freeze(['elementor.regenerate','elementor']),
  Object.freeze(['elementor.replace_document','elementor']),
  Object.freeze(['filesystem.create_text','files']),
  Object.freeze(['filesystem.delete_text','files']),
  Object.freeze(['filesystem.inspect','files']),
  Object.freeze(['filesystem.list','files']),
  Object.freeze(['filesystem.read_text','files']),
  Object.freeze(['filesystem.write_text','files']),
  Object.freeze(['gutenberg.inspect','elementor']),
  Object.freeze(['gutenberg.patch','elementor']),
  Object.freeze(['gutenberg.replace','elementor']),
  Object.freeze(['media.assign','media']),
  Object.freeze(['media.get','media']),
  Object.freeze(['media.import','media']),
  Object.freeze(['media.list','media']),
  Object.freeze(['media.regenerate','media']),
  Object.freeze(['media.rename','media']),
  Object.freeze(['media.update','media']),
  Object.freeze(['maintenance.cache_capabilities','settings']),
  Object.freeze(['maintenance.cache_flush','settings']),
  Object.freeze(['menu.create','content']),
  Object.freeze(['menu.delete','content']),
  Object.freeze(['menu.delete_restore','content']),
  Object.freeze(['menu.get','content']),
  Object.freeze(['menu.item_upsert','content']),
  Object.freeze(['menu.list','content']),
  Object.freeze(['menu.location_set','content']),
  Object.freeze(['menu.update','content']),
  Object.freeze(['meta.delete','content']),
  Object.freeze(['meta.get','content']),
  Object.freeze(['meta.update','content']),
  Object.freeze(['multisite.site.create','users']),
  Object.freeze(['multisite.site.delete','users']),
  Object.freeze(['multisite.site.list','users']),
  Object.freeze(['multisite.site.update','users']),
  Object.freeze(['network_option.delete','settings']),
  Object.freeze(['network_option.get','settings']),
  Object.freeze(['network_option.update','settings']),
  Object.freeze(['option.delete','settings']),
  Object.freeze(['option.get','settings']),
  Object.freeze(['option.update','settings']),
  Object.freeze(['plugin.activate','plugins']),
  Object.freeze(['plugin.directory.search','plugins']),
  Object.freeze(['plugin.deactivate','plugins']),
  Object.freeze(['plugin.delete','plugins']),
  Object.freeze(['plugin.install','plugins']),
  Object.freeze(['plugin.install_package','plugins']),
  Object.freeze(['plugin.list','plugins']),
  Object.freeze(['gtranslate.settings.inspect','seo']),
  Object.freeze(['gtranslate.settings.update','seo']),
  Object.freeze(['gtranslate.settings.restore','seo']),
  Object.freeze(['optimizer.settings.inspect','settings']),
  Object.freeze(['optimizer.settings.update','settings']),
  Object.freeze(['optimizer.settings.restore','settings']),
  Object.freeze(['plugin.audit.inspect','plugins']),
  Object.freeze(['plugin.settings.catalog','plugins']),
  Object.freeze(['plugin.settings.inspect','plugins']),
  Object.freeze(['plugin.settings.update','plugins']),
  Object.freeze(['plugin.update','plugins']),
  Object.freeze(['portfolio.case_text_update','content']),
  Object.freeze(['post.draft_title.read','content']),
  Object.freeze(['post.draft_title.prepare','content']),
  Object.freeze(['post.draft_title.apply','content']),
  Object.freeze(['post.create','content']),
  Object.freeze(['post.get','content']),
  Object.freeze(['post.list','content']),
  Object.freeze(['post.restore','content']),
  Object.freeze(['post.restore_revision','content']),
  Object.freeze(['post.revisions','content']),
  Object.freeze(['post.revisions_prune','content']),
  Object.freeze(['post.revisions_restore','content']),
  Object.freeze(['post.trash','content']),
  Object.freeze(['post.update','content']),
  Object.freeze(['post.literal_replace','content']),
  Object.freeze(['site_editor.global_styles.inspect','elementor']),
  Object.freeze(['site_editor.global_styles.restore','elementor']),
  Object.freeze(['site_editor.global_styles.update','elementor']),
  Object.freeze(['site_editor.template.inspect','elementor']),
  Object.freeze(['site_editor.template.list','elementor']),
  Object.freeze(['site_editor.template.restore','elementor']),
  Object.freeze(['site_editor.template.update','elementor']),
  Object.freeze(['site.identity.inspect','settings']),
  Object.freeze(['site.identity.update','settings']),
  Object.freeze(['site.identity.restore','settings']),
  Object.freeze(['rewrite.flush','settings']),
  Object.freeze(['role.create','users']),
  Object.freeze(['role.delete','users']),
  Object.freeze(['role.list','users']),
  Object.freeze(['role.update','users']),
  Object.freeze(['system.doctor','settings']),
  Object.freeze(['term.assign','content']),
  Object.freeze(['term.create','content']),
  Object.freeze(['term.delete','content']),
  Object.freeze(['term.get','content']),
  Object.freeze(['term.list','content']),
  Object.freeze(['term.update','content']),
  Object.freeze(['theme.delete','themes']),
  Object.freeze(['theme.install','themes']),
  Object.freeze(['theme.install_package','themes']),
  Object.freeze(['theme.list','themes']),
  Object.freeze(['theme.switch','themes']),
  Object.freeze(['theme.update','themes']),
  Object.freeze(['theme_mod.get','themes']),
  Object.freeze(['theme_mod.remove','themes']),
  Object.freeze(['theme_mod.update','themes']),
  Object.freeze(['user.create','users']),
  Object.freeze(['user.delete','users']),
  Object.freeze(['user.get','users']),
  Object.freeze(['user.list','users']),
  Object.freeze(['user.update','users']),
  Object.freeze(['user.force_password_reset','users']),
  Object.freeze(['woocommerce.attribute.create','woocommerce']),
  Object.freeze(['woocommerce.attribute.delete','woocommerce']),
  Object.freeze(['woocommerce.attribute.list','woocommerce']),
  Object.freeze(['woocommerce.attribute.update','woocommerce']),
  Object.freeze(['woocommerce.customer.get','woocommerce']),
  Object.freeze(['woocommerce.order.get','woocommerce']),
  Object.freeze(['woocommerce.order.list','woocommerce']),
  Object.freeze(['woocommerce.shipping_zone.get','woocommerce']),
  Object.freeze(['woocommerce.shipping_zone.list','woocommerce']),
  Object.freeze(['woocommerce.tax_class.list','woocommerce']),
  Object.freeze(['woocommerce.tax_rate.list','woocommerce']),
  Object.freeze(['woocommerce.coupon.create','woocommerce']),
  Object.freeze(['woocommerce.coupon.get','woocommerce']),
  Object.freeze(['woocommerce.coupon.list','woocommerce']),
  Object.freeze(['woocommerce.coupon.update','woocommerce']),
  Object.freeze(['woocommerce.product.create','woocommerce']),
  Object.freeze(['woocommerce.product.delete','woocommerce']),
  Object.freeze(['woocommerce.product.get','woocommerce']),
  Object.freeze(['woocommerce.fulfillment.locations.inspect','woocommerce']),
  Object.freeze(['woocommerce.fulfillment.locations.update','woocommerce']),
  Object.freeze(['woocommerce.fulfillment.locations.restore','woocommerce']),
  Object.freeze(['woocommerce.fulfillment.create','woocommerce']),
  Object.freeze(['woocommerce.fulfillment.restore_created','woocommerce']),
  Object.freeze(['woocommerce.operations.list','woocommerce']),
  Object.freeze(['woocommerce.operations.inspect','woocommerce']),
  Object.freeze(['woocommerce.operations.update','woocommerce']),
  Object.freeze(['woocommerce.operations.restore','woocommerce']),
  Object.freeze(['woocommerce.settings.catalog','woocommerce']),
  Object.freeze(['woocommerce.settings.inspect','woocommerce']),
  Object.freeze(['woocommerce.settings.section.inspect','woocommerce']),
  Object.freeze(['woocommerce.settings.value.inspect','woocommerce']),
  Object.freeze(['woocommerce.settings.update','woocommerce']),
  Object.freeze(['woocommerce.settings.restore','woocommerce']),
  Object.freeze(['woocommerce.product.list','woocommerce']),
  Object.freeze(['woocommerce.product.update','woocommerce']),
  Object.freeze(['woocommerce.variation.create','woocommerce']),
  Object.freeze(['woocommerce.variation.get','woocommerce']),
  Object.freeze(['woocommerce.variation.list','woocommerce']),
  Object.freeze(['woocommerce.variation.update','woocommerce']),
  Object.freeze(['wordpress.abilities','settings']),
  Object.freeze(['wordpress.ability.read','settings']),
  Object.freeze(['yoast.features.inspect','seo']),
  Object.freeze(['yoast.features.update','seo']),
  Object.freeze(['yoast.features.restore','seo']),
  Object.freeze(['yoast.native.capabilities','seo']),
  Object.freeze(['yoast.native.scores','seo']),
  Object.freeze(['yoast.native.post.inspect','seo']),
  Object.freeze(['yoast.native.post.update','seo']),
  Object.freeze(['yoast.native.post.restore','seo']),
  Object.freeze(['yoast.snippet.inspect','seo']),
  Object.freeze(['yoast.snippet.update','seo']),
  Object.freeze(['yoast.snippet.restore','seo']),
  Object.freeze(['yoast.templates.inspect','seo']),
  Object.freeze(['yoast.templates.update','seo']),
  Object.freeze(['yoast.templates.restore','seo']),
  Object.freeze(['yoast.site_representation.inspect','seo']),
  Object.freeze(['yoast.site_representation.update','seo']),
  Object.freeze(['yoast.site_representation.restore','seo']),
  Object.freeze(['yoast.inspect','seo']),
  Object.freeze(['yoast.update','seo']),
]);
const ACTION_DOMAIN_BY_NAME=new Map(MANAGEMENT_EXECUTION_ACTION_DOMAIN_ENTRIES);
export const MANAGEMENT_EXECUTION_DEDICATED_ACTIONS=Object.freeze({
  'settings.restore':'rollback_only',
  'recovery.issue':'signed_system_recovery',
  'recovery.verify':'signed_system_recovery',
  'recovery.restore':'signed_system_recovery',
});

const SENSITIVE_ACTIONS=new Set([
  'comment.get','comment.list','comment.trash','comment.update','comment.inspect','comment.moderate',
  'multisite.site.create','multisite.site.delete','multisite.site.list','multisite.site.update',
  'user.create','user.delete','user.get','user.list','user.update','user.force_password_reset','user.inspect',
  'role.create','role.update','role.delete',
  'woocommerce.customer.get','woocommerce.order.get','woocommerce.order.list',
  'shop.inspect','shop.order_update','shop.coupon','wordpress.ability.read',
]);
const SYSTEM_ACTIONS=new Set([
  'connector.update.apply','core.update','multisite.site.delete',
  'recovery.issue','recovery.verify','recovery.restore',
  'plugin.delete','plugin.install','plugin.install_package','plugin.update',
  'theme.delete','theme.install','theme.install_package','theme.update',
]);
const ACTION=/^[a-z0-9][a-z0-9._-]{1,159}$/;
const HEX=/^[a-f0-9]{64}$/;
const plain=v=>v!==null&&typeof v==='object'&&!Array.isArray(v)&&
  (Object.getPrototypeOf(v)===Object.prototype||Object.getPrototypeOf(v)===null);

export function managementDomainForAction(action){
  if(typeof action!=='string'||!ACTION.test(action)||CONTROL_ACTIONS.has(action))return null;
  const key=ACTION_DOMAIN_BY_NAME.get(action);
  return key?MANAGEMENT_EXECUTION_DOMAINS.find(domain=>domain.key===key)??null:null;
}
export function isSensitiveManagementAction(action){
  return typeof action==='string'&&SENSITIVE_ACTIONS.has(action);
}
export function isSystemManagementAction(action){
  return SYSTEM_ACTIONS.has(action)||/^(?:core|plugin|theme)\.(?:update|install|delete)(?:_|$)/.test(action);
}
// The direct core route is not a generic domain and cannot be selected by a
// normal batch tool. It reuses the established settings/system OAuth scopes.
export const DIRECT_CORE_DOMAIN='core_control';
const DIRECT_TARGETS=new Map(['plugin','theme'].flatMap(type=>['issue','verify','update','restore'].map(kind=>[
  `${type}_${kind}_control`,Object.freeze({type,kind,action:kind==='update'?`${type}.update`:`recovery.${kind}`,targetAction:`${type}.update`,domain:type==='plugin'?'plugins':'themes'})
])));
export function directControlForDomain(domainKey){
  return domainKey===DIRECT_CORE_DOMAIN?{kind:'core',action:'core.update',targetAction:'core.update',domain:'settings'}:DIRECT_TARGETS.get(domainKey)??null;
}
export function directControlGrants(domainKey){
  const control=directControlForDomain(domainKey);
  return control?[...new Set([control.action,control.targetAction])]:[];
}
export function managementExecutionDomain(domainKey){
  return MANAGEMENT_EXECUTION_DOMAINS.find(x=>x.key===(directControlForDomain(domainKey)?.domain??domainKey));
}
// All recovery references are opaque IDs. The signed native provider token is
// retained locally, never supplied by a caller or returned to the model.
export function validateDirectControlOperations(domainKey,operations,mode){
  const control=directControlForDomain(domainKey);
  const op=Array.isArray(operations)&&operations.length===1?operations[0]:null;
  if(!control||!['preview','apply'].includes(mode)||!plain(op)||op.action!==control.action||!plain(op.payload)||
    Object.keys(op).some(k=>!['action','payload','expected_fingerprint'].includes(k))||
    (mode==='preview'?Object.hasOwn(op,'expected_fingerprint'):typeof op.expected_fingerprint!=='string'||!HEX.test(op.expected_fingerprint))||
    (control.kind==='verify'&&mode==='apply'))throw new Error('Invalid dedicated system control');
  const payload=op.payload;
  if(control.kind==='core'){
    if(Object.keys(payload).length!==0)throw new Error('Direct Core requires an empty payload');
  }else{
    const keys=['type','target','action',...(control.kind==='issue'?[]:['recovery_id']),...(control.kind==='update'?['expected_target_version']:[])];
    if(Object.keys(payload).length!==keys.length||keys.some(k=>!Object.hasOwn(payload,k))||payload.type!==control.type||payload.action!==control.targetAction||
      typeof payload.target!=='string'||!(control.type==='plugin'?/^[A-Za-z0-9_-]+\/[A-Za-z0-9._-]+\.php$/:/^[A-Za-z0-9_-]+$/).test(payload.target)||payload.target.length>160||
      (control.kind!=='issue'&&(typeof payload.recovery_id!=='string'||!/^[a-f0-9]{32}$/.test(payload.recovery_id)))||
      (control.kind==='update'&&(typeof payload.expected_target_version!=='string'||!/^([0-9][0-9A-Za-z.+-]{0,79})$/.test(payload.expected_target_version))))throw new Error('Invalid exact recovery target or reference');
  }
  return [{action:control.action,payload:{...payload},...(mode==='apply'?{expected_fingerprint:op.expected_fingerprint}:{})}];
}
export function validateDirectCoreOperations(operations,mode){return validateDirectControlOperations(DIRECT_CORE_DOMAIN,operations,mode);}
export function validDirectCorePreview(data){
  return plain(data)&&data.would_update===true&&data.rollback_supported===false&&
    typeof data.current_fingerprint==='string'&&HEX.test(data.current_fingerprint)&&
    typeof data.current_version==='string'&&data.current_version.length>0&&typeof data.target_version==='string'&&
    data.target_version.length>0&&data.target_version!==data.current_version;
}
export function validDirectCoreResult(data){
  return plain(data)&&data.updated===true&&data.rollback_supported===false&&data.readback_verified===true&&
    data.health_verified===true&&!Object.hasOwn(data,'rollback_request_id')&&
    typeof data.target_version==='string'&&data.target_version.length>0&&data.installed_version===data.target_version;
}
export function validDirectControlPreview(domainKey,op,data){
  const c=directControlForDomain(domainKey);
  if(!c||!plain(data))return false;
  if(c.kind==='core')return validDirectCorePreview(data);
  const p=op.payload;
  if(data.action!==p.action||data.type!==p.type||data.target!==p.target||
    (c.kind!=='issue'&&data.recovery_id!==p.recovery_id)||typeof data.current_fingerprint!=='string'||!HEX.test(data.current_fingerprint))return false;
  if(c.kind==='verify')return data.verified===true&&typeof data.backup_fingerprint==='string'&&HEX.test(data.backup_fingerprint);
  if(c.kind==='issue')return data.would_issue===true;
  if(typeof data.backup_fingerprint!=='string'||!HEX.test(data.backup_fingerprint))return false;
  if(c.kind==='restore')return data.would_restore===true&&data.verified===true&&data.backup_fingerprint!==data.current_fingerprint;
  return c.kind==='update'&&data.would_update===true&&data.target_version===p.expected_target_version&&data.verified===true;
}
export function validDirectControlResult(domainKey,op,data,evidence){
  const c=directControlForDomain(domainKey);
  if(!c||!plain(data))return false;
  if(c.kind==='core')return validDirectCoreResult(data)&&data.target_version===evidence?.target_version;
  const p=op.payload;
  if(data.action!==p.action||data.type!==p.type||data.target!==p.target||typeof data.recovery_id!=='string'||!/^[a-f0-9]{32}$/.test(data.recovery_id)||
    (c.kind!=='issue'&&data.recovery_id!==p.recovery_id)||data.verified!==true||data.readback_verified!==true)return false;
  if(c.kind==='issue')return typeof data.backup_fingerprint==='string'&&HEX.test(data.backup_fingerprint)&&data.backup_fingerprint===op.expected_fingerprint&&!Object.hasOwn(data,'signature');
  const backup=evidence?.backup_fingerprint;
  if(typeof backup!=='string'||!HEX.test(backup)||data.backup_fingerprint!==backup)return false;
  if(c.kind==='restore')return data.restored===true&&data.health_verified===true&&data.restored_fingerprint===backup&&data.restored_fingerprint!==op.expected_fingerprint;
  return c.kind==='update'&&data.updated===true&&data.installed_version===p.expected_target_version&&data.health_verified===true&&data.rollback_supported===true&&
    typeof data.target_fingerprint==='string'&&HEX.test(data.target_fingerprint)&&data.target_fingerprint!==backup;
}
export function managementScopesForOperations(domainKey,operations,mode){
  const domain=managementExecutionDomain(domainKey);
  if(!domain||!Array.isArray(operations)||!['preview','apply'].includes(mode))throw new Error('Unsupported management domain or mode');
  const scopes=[MANAGEMENT_EXECUTION_SCOPE,mode==='preview'?'sites:management-read':'sites:management-write',
    mode==='preview'?domain.readScope:domain.writeScope];
  if(operations.some(op=>isSensitiveManagementAction(op?.action)))scopes.push(MANAGEMENT_EXECUTION_SENSITIVE_SCOPE);
  if(directControlForDomain(domainKey)||operations.some(op=>isSystemManagementAction(op?.action)))scopes.push(MANAGEMENT_EXECUTION_SYSTEM_SCOPE);
  return [...new Set(scopes)];
}
export const MANAGEMENT_EXECUTION_PAYLOAD_DEPTH=59;
function validPayloadDepth(value,depth=1){
  if(value===null||typeof value!=='object')return true;
  if(depth>MANAGEMENT_EXECUTION_PAYLOAD_DEPTH)return false;
  return Object.values(value).every(child=>validPayloadDepth(child,depth+1));
}
export function validateManagementOperations(domainKey,operations,mode){
  if(directControlForDomain(domainKey))return validateDirectControlOperations(domainKey,operations,mode);
  const domain=MANAGEMENT_EXECUTION_DOMAINS.find(x=>x.key===domainKey);
  if(!domain||!Array.isArray(operations)||operations.length<1||operations.length>25||
    !['preview','apply'].includes(mode))throw new Error('Management batch must contain 1-25 operations for one domain');
  const normalized=[];
  for(const [index,op] of operations.entries()){
    if(!plain(op)||!Object.hasOwn(op,'action')||!Object.hasOwn(op,'payload')||
      Object.keys(op).some(k=>!['action','payload','expected_fingerprint','expected_state_token'].includes(k))||
      typeof op.action!=='string'||!ACTION.test(op.action)||CONTROL_ACTIONS.has(op.action)||['core.update','plugin.update','theme.update'].includes(op.action)||
      managementDomainForAction(op.action)?.key!==domainKey||!plain(op.payload)){
      throw new Error('Unsupported or malformed management operation at index '+index);
    }
    if(['woocommerce.coupon.create','woocommerce.coupon.update'].includes(op.action)||(op.action==='shop.coupon'&&op.payload.operation!=='update'))throw new Error('Coupon create/delete not available without verified native recovery');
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
