import {readProfile} from './native-read-profile.mjs';
import { OAuthResourceServer, insufficientScope } from '@cloudflare/workers-oauth-provider';
import { createCentralServer } from './central-server.mjs';
import { createMcpHandler, getMcpAuthContext } from 'agents/mcp/server';
import { env as bindings, WorkerEntrypoint } from 'cloudflare:workers';
import { z } from 'zod';
import { AccessDenied } from './site-policy.mjs';
import { createPrivateEnrollment } from './pairing-challenge.mjs';
import { outboundReady, outboundConfigurationReady, outboundConfigurationUrl, isOutboundReadRoute, handleOutboundReadHttp, queueTool, loadOutboundKeys } from './outbound-read-http.mjs';
import { createPrivateOutboundFirstSetup } from './outbound-first-approval.mjs';
import {fileCanaryReady,fileCanaryTool,fileCanaryScopeChallenge,isFileCanaryRoute,handleFileCanaryHttp} from './outbound-file-canary.mjs';
import {FILE_CANARY_SCOPE} from './outbound-file-canary-policy.mjs';
import {MANAGEMENT_READ_SCOPE,MANAGEMENT_READ_ACTIONS,managementReadReady,managementReadTool,managementReadScopeChallenge,isManagementReadRoute,handleManagementReadHttp} from './outbound-management-read.mjs';
import {STAGING} from '../staging-config.mjs';
import {wakeQueued,refreshForRequest} from './outbound-wake.mjs';
import {MANAGEMENT_WRITE_SCOPE,managementWriteReady,managementWriteTool,managementWriteScopeChallenge} from './outbound-management-write.mjs';
import { delegateDraftTitle, draftTitleAvailable, DRAFT_TITLE_SCOPE } from './draft-title-delegation.mjs';
import { delegateDirectDraftTitle, directDraftTitleAvailable } from './direct-draft-title-delegation.mjs';
import {DIRECT_DRAFT_TITLE_SCOPE} from './direct-draft-title-broker.mjs';
import {CAPABILITIES,DIRECT_MANAGEMENT_SCOPES} from './management-policy.mjs';
import { delegateManagement, managementAvailable, delegateDirectManagement, directManagementAvailable } from './management-delegation.mjs';
import {managementExecutionReady,managementExecutionWriteReady,managementExecutionTool,managementRollbackTool} from './outbound-management-execution.mjs';
import {DIRECT_CORE_DOMAIN,directControlForDomain,isSensitiveManagementAction,MANAGEMENT_EXECUTION_SCOPE,MANAGEMENT_EXECUTION_DOMAINS,MANAGEMENT_EXECUTION_READ_SCOPES,MANAGEMENT_EXECUTION_WRITE_SCOPES,MANAGEMENT_EXECUTION_SENSITIVE_SCOPE,MANAGEMENT_EXECUTION_SYSTEM_SCOPE} from './management-execution-policy.mjs';

const READ_SCOPE = 'sites:read';
// Each alternative still needs the exact capability scope and independent site consent.
const scopedSchemes=(scopes)=>({securitySchemes:scopes.map(scope=>({type:'oauth2',scopes:[READ_SCOPE,scope]}))});
const combinedScopedScheme=(scopes)=>({securitySchemes:[{type:'oauth2',scopes:[READ_SCOPE,...scopes]}]});
const selected=readProfile(bindings.SITE_ENROLLMENT_PROFILE);

function requestActor(context) {
  // These fields are populated only by a validated OAuth resource-server token.
  const scopes = context?.http?.authInfo?.scopes;
  const props = getMcpAuthContext()?.props;
  if (!Array.isArray(scopes) || !scopes.includes(READ_SCOPE) ||
      !props || typeof props !== 'object') {
    throw new AccessDenied('Missing authenticated site-read identity');
  }
  return {
    verified: true,
    tenantId: props.tenantId,
    subject: props.userId,
    scopes,
  };
}

function toolResponse(payload) {
  return { content: [{type: 'text', text: JSON.stringify(payload)}] };
}

function toolFailure() {
  // Do not disclose WordPress identifiers or other tenants on failures.
  return { isError: true, content: [{type: 'text', text: 'This site is unavailable or access was denied.'}] };
}

function createServer() {
  const server = createCentralServer({registry: bindings.REGISTRY, broker: bindings.SITE_READ_BROKER, requestActor, profile:selected.id});

  // Fixed first-party browser entry, offered by the SAME app. This is not
  // an OAuth token, automatic enrollment or an app reconfiguration API.
  const inboundSetup=bindings.SITE_ENROLLMENT_ENABLED==='1'&&bindings.MCP_SERVER_URL===STAGING.resource&&
    bindings.AUTH_SERVER_URL===STAGING.issuer&&typeof bindings.SITE_READ_BROKER?.fetch==='function'&&
    typeof bindings.AUTH_SERVER?.validateToken==='function';
  const outboundSetup=outboundConfigurationReady(bindings);
  // Deployment configuration also prohibits mixing these two profiles.
  if(inboundSetup!==outboundSetup){
    server.registerTool('wordpress_site_configuration',{
      description:'Open the existing Webactueel WordPress Connector browser setup for an already approved WordPress site. Returns a fixed URL; the user must sign in and independently grant WordPress read access in the browser. Does not enroll, approve or modify a site.',
      annotations:{readOnlyHint:true,destructiveHint:false,idempotentHint:true,openWorldHint:false},
      _meta:{securitySchemes:[{type:'oauth2',scopes:[READ_SCOPE]}]},
      inputSchema:{},
    },async (_input,context)=>{
      try{
        const actor=requestActor(context);
        if(actor.tenantId!==STAGING.tenant||!/^[1-9][0-9]{2,19}$/.test(actor.subject))return toolFailure();
        return toolResponse({configuration_url:outboundSetup?outboundConfigurationUrl(bindings,actor):STAGING.issuer+selected.configure,access:'read-only',status:'requires-browser-admin-consent'});
      }catch{return toolFailure();}
    });
  }

  if (outboundReady(bindings)) {
    server.registerTool('wordpress_site_identity_read_queued', {
      description: 'Queue an approved read of the WordPress site identity in the central service, or collect its one-use result. Provide exactly one of site_url (the exact HTTPS website root) or site_id (from the approved site list). Collect using the returned site_id and job_id, or the same site_url and job_id. This creates a temporary job or consumes its result; do not retry blindly. Where explicitly enabled, the staging wake signal requests immediate processing; otherwise WordPress cron normally pulls every 15 minutes. A wake acknowledgement is not execution. Pending is not success. Never changes WordPress or reads posts, files or plugins.',
      annotations: {readOnlyHint:false,destructiveHint:false,idempotentHint:false,openWorldHint:false},
      _meta: {securitySchemes:[{type:'oauth2',scopes:[READ_SCOPE]}]},
      inputSchema: {
        site_id:z.string().min(3).max(80).optional(),
        site_url:z.string().max(253).optional(),
        job_id:z.string().regex(/^[a-f0-9]{32}$/).optional(),
      },
    },async ({site_id,site_url,job_id},context)=>{
      try{
        const actor=requestActor(context),result=await queueTool(bindings,actor,site_id,job_id,site_url);
        return toolResponse(job_id===undefined?await wakeQueued(bindings,actor,result,'identity',loadOutboundKeys):result);
      }
      catch{return toolFailure();}
    });
  }

  // One isolated file roundtrip. No arbitrary path, file contents or action
  // can be supplied by the MCP caller. Separate owner consent is signed by WP.
  if(fileCanaryReady(bindings)){
    server.registerTool('wordpress_file_canary_queued',{
      description:'Request one disposable inert TXT-file roundtrip on the exact operator-approved staging site, or inspect the existing job by ID. The WordPress administrator must separately approve the generated file in the existing settings screen. Creates, reads, changes, verifies, restores and removes only that file. No existing files, active code, production or general write access. Never retry an unknown outcome. An explicitly enabled successor can be requested only with retry_of_job_id for an expired never-dispatched job; fresh local approval of the returned job ID is required.',
      annotations:{readOnlyHint:false,destructiveHint:true,idempotentHint:false,openWorldHint:false},
      _meta:scopedSchemes([FILE_CANARY_SCOPE]),
      inputSchema:{site_url:z.string().max(253),job_id:z.string().length(32).regex(/^[a-f0-9]+$/).optional(),retry_of_job_id:z.string().length(32).regex(/^[a-f0-9]+$/).optional()},
    },async({site_url,job_id,retry_of_job_id},context)=>{
      try{
        const actor=requestActor(context);
        if(!actor.scopes.includes(FILE_CANARY_SCOPE))return await fileCanaryScopeChallenge(bindings,actor,site_url);
        return toolResponse(await fileCanaryTool(bindings,actor,site_url,job_id,retry_of_job_id));
      }catch{return {isError:true,content:[{type:'text',text:'File canary unavailable. Do not enqueue a duplicate or retry an unknown outcome.'}]};}
    });
  }

  if(managementReadReady(bindings)){
    server.registerTool('wordpress_management_read_queued',{
      description:'Request or collect one explicitly owner-authorized native WordPress inventory action via the existing signed connection. Exact site URL, action and optional existing job ID. The catalog distinguishes registered from centrally supported and locally approved actions. Returns bounded metadata only: plugins/themes, installed builder availability, filesystem prerequisites, first 50 published non-password-protected posts/pages or public catalogue products, and ACF field-group summaries. No writes, file bytes, raw content, field values, customer/order data, credentials or arbitrary execution.',
      annotations:{readOnlyHint:false,destructiveHint:false,idempotentHint:false,openWorldHint:false},
      _meta:scopedSchemes([MANAGEMENT_READ_SCOPE]),
      inputSchema:{site_url:z.string().max(253),action:z.enum(MANAGEMENT_READ_ACTIONS),job_id:z.string().regex(/^[a-f0-9]{32}$/).optional()},
    },async({site_url,action,job_id},context)=>{
      try{
        const actor=requestActor(context);
        if(!actor.scopes.includes(MANAGEMENT_READ_SCOPE))return await managementReadScopeChallenge(bindings,actor,site_url,action);
        if(job_id===undefined)await refreshForRequest(bindings,actor,site_url,loadOutboundKeys);
        const result=await managementReadTool(bindings,actor,site_url,action,job_id);
        return toolResponse(job_id===undefined?await wakeQueued(bindings,actor,result,'management',loadOutboundKeys):result);
      }catch{return toolFailure();}
    });
  }

  if(managementExecutionReady(bindings)){
    const operationSchema=z.object({
      action:z.string().min(2).max(160),
      payload:z.record(z.string(),z.any()),
      expected_fingerprint:z.string().regex(/^[a-f0-9]{64}$/).optional(),
      expected_state_token:z.string().regex(/^[a-f0-9]{64}$/).optional(),
    }).strict();
    for(const domain of MANAGEMENT_EXECUTION_DOMAINS){
      server.registerTool('wordpress_management_'+domain.key+'_preview',{
        description:'Prepare a bounded 1-25 action preview for the exact approved WordPress site and domain. No mutation occurs. Every leaf must have an active local owner grant. Sensitive or system-update previews require explicit confirmation of this request (confirm=true). A mutation can be applied only if its native preview supplies a stale-state fingerprint and a verified rollback contract. Use job_id to collect the preview result. If preview_already_pending is returned, no new preview was created: collect the existing authorized request using existing_request_id and existing_job_id, rather than retrying.',
        annotations:{readOnlyHint:false,destructiveHint:false,idempotentHint:false,openWorldHint:false},
        _meta:combinedScopedScheme([MANAGEMENT_EXECUTION_SCOPE,MANAGEMENT_READ_SCOPE,domain.readScope]),
        inputSchema:{site_url:z.string().max(253),request_id:z.string().regex(/^[A-Za-z0-9_-]{12,80}$/),
          operations:z.array(operationSchema).min(1).max(25).optional(),confirm:z.boolean().optional(),job_id:z.string().regex(/^[a-f0-9]{32}$/).optional()},
      },async(input,context)=>{
        try{
          const actor=requestActor(context);
          if(input.job_id===undefined)await refreshForRequest(bindings,actor,input.site_url,loadOutboundKeys);
          const result=await managementExecutionTool(bindings,actor,domain.key,input,'preview');
          return result?.isError?result:toolResponse(input.job_id===undefined?await wakeQueued(bindings,actor,result,'management',loadOutboundKeys):result);
        }catch{return toolFailure();}
      });
    }
  }
  if(managementExecutionWriteReady(bindings)){
    for(const domain of MANAGEMENT_EXECUTION_DOMAINS){
      server.registerTool('wordpress_management_'+domain.key+'_apply',{
        description:'Apply the exact previously collected preview for this WordPress site and domain. Call only after the user explicitly approves this exact preview; a general request for an outcome is not approval for destructive, sensitive, system-update, ecommerce or file-deletion actions. Requires confirm=true and the preview_id returned by the preview tool. All mutation leaves need the original fingerprint, a native rollback snapshot and verified readback. Unknown outcomes are never retried automatically. No publishing or deployment occurs outside the site-side action policy.',
        annotations:{readOnlyHint:false,destructiveHint:true,idempotentHint:false,openWorldHint:false},
        _meta:combinedScopedScheme([MANAGEMENT_EXECUTION_SCOPE,MANAGEMENT_WRITE_SCOPE,domain.writeScope]),
        inputSchema:{site_url:z.string().max(253),request_id:z.string().regex(/^[A-Za-z0-9_-]{12,80}$/),
          preview_id:z.string().regex(/^[a-f0-9]{32}$/).optional(),confirm:z.literal(true).optional(),
          job_id:z.string().regex(/^[a-f0-9]{32}$/).optional()},
      },async(input,context)=>{
        try{
          const actor=requestActor(context);
          if(input.job_id===undefined)await refreshForRequest(bindings,actor,input.site_url,loadOutboundKeys);
          const result=await managementExecutionTool(bindings,actor,domain.key,input,'apply');
          return result?.isError?result:toolResponse(input.job_id===undefined?await wakeQueued(bindings,actor,result,'management',loadOutboundKeys):result);
        }catch{return {isError:true,content:[{type:'text',text:'Management apply was not verified. Inspect the existing request and site state; do not retry automatically.'}]};}
      });
    }
  }

  if(managementExecutionReady(bindings)){
    server.registerTool('wordpress_management_core_preview',{
      description:'Preview exactly one native Core update on the approved site, without mutation or recovery snapshot. Requires explicit system scope and confirm=true. Collect with job_id.',
      annotations:{readOnlyHint:false,destructiveHint:false,idempotentHint:false,openWorldHint:false},
      _meta:combinedScopedScheme([MANAGEMENT_EXECUTION_SCOPE,MANAGEMENT_READ_SCOPE,'sites:management:settings:read',MANAGEMENT_EXECUTION_SYSTEM_SCOPE]),
      inputSchema:{site_url:z.string().max(253),request_id:z.string().regex(/^[A-Za-z0-9_-]{12,80}$/),confirm:z.literal(true).optional(),job_id:z.string().regex(/^[a-f0-9]{32}$/).optional()},
    },async(input,context)=>{
      try{
        const actor=requestActor(context);
        if(input.job_id===undefined)await refreshForRequest(bindings,actor,input.site_url,loadOutboundKeys);
        const request=input.job_id===undefined?{...input,operations:[{action:'core.update',payload:{}}]}:input;
        const result=await managementExecutionTool(bindings,actor,DIRECT_CORE_DOMAIN,request,'preview');
        return result?.isError?result:toolResponse(input.job_id===undefined?await wakeQueued(bindings,actor,result,'management',loadOutboundKeys):result);
      }catch{return toolFailure();}
    });
  }
  if(managementExecutionWriteReady(bindings)){
    server.registerTool('wordpress_management_core_apply',{
      description:'Apply one exact approved Core preview, with no Connector rollback. A successful result requires independent installed version and health readback. Never retry an uncertain update.',
      annotations:{readOnlyHint:false,destructiveHint:true,idempotentHint:false,openWorldHint:false},
      _meta:combinedScopedScheme([MANAGEMENT_EXECUTION_SCOPE,MANAGEMENT_WRITE_SCOPE,'sites:management:settings:write',MANAGEMENT_EXECUTION_SYSTEM_SCOPE]),
      inputSchema:{site_url:z.string().max(253),request_id:z.string().regex(/^[A-Za-z0-9_-]{12,80}$/),preview_id:z.string().regex(/^[a-f0-9]{32}$/).optional(),confirm:z.literal(true).optional(),job_id:z.string().regex(/^[a-f0-9]{32}$/).optional()},
    },async(input,context)=>{
      try{
        const actor=requestActor(context);
        if(input.job_id===undefined)await refreshForRequest(bindings,actor,input.site_url,loadOutboundKeys);
        const result=await managementExecutionTool(bindings,actor,DIRECT_CORE_DOMAIN,input,'apply');
        return result?.isError?result:toolResponse(input.job_id===undefined?await wakeQueued(bindings,actor,result,'management',loadOutboundKeys):result);
      }catch{return toolFailure();}
    });
  }

  if(managementExecutionReady(bindings)){
    const controlInput={site_url:z.string().max(253),request_id:z.string().regex(/^[A-Za-z0-9_-]{12,80}$/),
      kind:z.enum(['issue','verify','update','restore']),type:z.enum(['plugin','theme']),
      job_id:z.string().regex(/^[a-f0-9]{32}$/).optional()};
    server.registerTool('wordpress_management_recovery_preview',{
      description:'Preview or collect one target-bound plugin/theme recovery control. Fully scoped owner and system permissions required. Issue/verify/update/restore are bounded to one exact existing target. Recovery IDs are opaque; never supply a signature. No mutation in preview.',
      annotations:{readOnlyHint:false,destructiveHint:false,idempotentHint:false,openWorldHint:false},
      _meta:{securitySchemes:['plugins','themes'].map(domain=>({type:'oauth2',scopes:[READ_SCOPE,MANAGEMENT_EXECUTION_SCOPE,MANAGEMENT_READ_SCOPE,`sites:management:${domain}:read`,MANAGEMENT_EXECUTION_SYSTEM_SCOPE]}))},
      inputSchema:{...controlInput,payload:z.record(z.string(),z.any()).optional(),confirm:z.literal(true).optional()},
    },async(input,context)=>{
      try{
        const actor=requestActor(context),domain=`${input.type}_${input.kind}_control`,control=directControlForDomain(domain);
        if(!control||(!input.job_id&&input.confirm!==true))throw new Error('Unconfirmed control');
        if(input.job_id===undefined)await refreshForRequest(bindings,actor,input.site_url,loadOutboundKeys);
        const request={site_url:input.site_url,request_id:input.request_id,...(input.job_id===undefined?{operations:[{action:control.action,payload:input.payload}],confirm:input.confirm}:{job_id:input.job_id})};
        const result=await managementExecutionTool(bindings,actor,domain,request,'preview');
        return result?.isError?result:toolResponse(input.job_id===undefined?await wakeQueued(bindings,actor,result,'management',loadOutboundKeys):result);
      }catch{return toolFailure();}
    });
    if(managementExecutionWriteReady(bindings))server.registerTool('wordpress_management_recovery_apply',{
      description:'Apply precisely one approved target-bound recovery issue, update or restore preview. Requires explicit confirm=true, original preview ID, current owner/system scopes and exact target grant. Verify is preview-only. Never retry uncertainty.',
      annotations:{readOnlyHint:false,destructiveHint:true,idempotentHint:false,openWorldHint:false},
      _meta:{securitySchemes:['plugins','themes'].map(domain=>({type:'oauth2',scopes:[READ_SCOPE,MANAGEMENT_EXECUTION_SCOPE,MANAGEMENT_WRITE_SCOPE,`sites:management:${domain}:write`,MANAGEMENT_EXECUTION_SYSTEM_SCOPE]}))},
      inputSchema:{...controlInput,preview_id:z.string().regex(/^[a-f0-9]{32}$/).optional(),confirm:z.literal(true).optional()},
    },async(input,context)=>{
      try{
        const actor=requestActor(context),domain=`${input.type}_${input.kind}_control`;
        if(input.kind==='verify')throw new Error('Verify is preview-only');
        if(input.job_id===undefined)await refreshForRequest(bindings,actor,input.site_url,loadOutboundKeys);
        const request={site_url:input.site_url,request_id:input.request_id,...(input.job_id===undefined?{preview_id:input.preview_id,confirm:input.confirm}:{job_id:input.job_id})};
        const result=await managementExecutionTool(bindings,actor,domain,request,'apply');
        return result?.isError?result:toolResponse(input.job_id===undefined?await wakeQueued(bindings,actor,result,'management',loadOutboundKeys):result);
      }catch{return toolFailure();}
    });
  }

  if(managementExecutionWriteReady(bindings)){
    for(const [domain,action,suffix] of [['settings','site.identity.update','settings'],['seo','yoast.snippet.update','seo'],['settings','settings.update','settings_fields'],['woocommerce','shop.coupon','woocommerce_coupon'],['themes','theme_mod.remove','theme_mod_remove'],['files','filesystem.create_text','file_create'],['files','filesystem.write_text','file_write'],['files','filesystem.delete_text','file_delete'],['users','role.create','role_create'],['users','role.update','role_update'],['users','role.delete','role_delete'],['settings','cron.schedule','cron_schedule'],['settings','cron.delete','cron_delete']]){
      server.registerTool('wordpress_management_'+suffix+'_rollback',{
        description:`Restore a single verified ${action} from this exact site within 24 hours, only after explicit user approval of that exact source job. The native restore checks that current state equals the written state and verifies readback. Original action grants and scopes are required. No arbitrary snapshot IDs or restore payloads. Collect with the same source_job_id and returned job_id. Never retry an uncertain rollback.`,
        annotations:{readOnlyHint:false,destructiveHint:true,idempotentHint:false,openWorldHint:false},
        _meta:combinedScopedScheme([MANAGEMENT_EXECUTION_SCOPE,MANAGEMENT_WRITE_SCOPE,`sites:management:${domain}:write`,...(isSensitiveManagementAction(action)?[MANAGEMENT_EXECUTION_SENSITIVE_SCOPE]:[])]),
        inputSchema:{site_url:z.string().max(253),source_job_id:z.string().regex(/^[a-f0-9]{32}$/),confirm:z.literal(true).optional(),job_id:z.string().regex(/^[a-f0-9]{32}$/).optional()},
      },async(input,context)=>{
        try{
          const actor=requestActor(context);
          if(input.job_id===undefined)await refreshForRequest(bindings,actor,input.site_url,loadOutboundKeys);
          const result=await managementRollbackTool(bindings,actor,input,domain,action);
          return result?.isError?result:toolResponse(input.job_id===undefined?await wakeQueued(bindings,actor,result,'management',loadOutboundKeys):result);
        }catch{return toolFailure();}
      });
    }
  }

  if(managementWriteReady(bindings)){
    server.registerTool('wordpress_management_write_queued',{
      description:'Queue or inspect an owner-authorized native site title/tagline update on the exact approved site. To enqueue, provide a unique request_id, fields, the current fingerprint from the site identity read, and confirm=true. To inspect, provide only the original site_url and request_id. A queued or dispatched job is not success. Never retry an unknown result. No generic options, arbitrary actions or credentials.',
      annotations:{readOnlyHint:false,destructiveHint:true,idempotentHint:false,openWorldHint:false},
      _meta:scopedSchemes([MANAGEMENT_WRITE_SCOPE]),
      inputSchema:{site_url:z.string().max(253),request_id:z.string().regex(/^[A-Za-z0-9_-]{12,80}$/),
        fields:z.object({blogname:z.string().max(100).optional(),blogdescription:z.string().max(240).optional()}).strict().optional(),
        expected_fingerprint:z.string().regex(/^[a-f0-9]{64}$/).optional(),confirm:z.literal(true).optional()},
    },async(input,context)=>{
      try{
        const actor=requestActor(context);
        if(!actor.scopes.includes(MANAGEMENT_WRITE_SCOPE))return await managementWriteScopeChallenge(bindings,actor,input.site_url);
        if(input.fields!==undefined)await refreshForRequest(bindings,actor,input.site_url,loadOutboundKeys);
        const result=await managementWriteTool(bindings,actor,input);
        return toolResponse(input.fields!==undefined?await wakeQueued(bindings,actor,result,'management',loadOutboundKeys):result);
      }catch{return {isError:true,content:[{type:'text',text:'Management write unavailable. Inspect the existing request before attempting another change.'}]};}
    });
  }

  // Keep all candidate writes unavailable to the separate production reader.
  if (selected.environment === 'staging' && bindings.DEPLOYMENT_MODE === 'staging') {
    if (draftTitleAvailable(bindings)) {
      server.registerTool('wordpress_draft_title_preview', {
        description: 'Prepare a title change for one already approved unpublished WordPress post. Reserves an expiring intent; does not modify WordPress.',
        annotations: {readOnlyHint: false, destructiveHint: false, idempotentHint: false, openWorldHint: false},
        _meta: scopedSchemes([DRAFT_TITLE_SCOPE]),
        inputSchema: { site_id: z.string().min(3).max(80), post_id: z.number().int().positive(),
          request_id: z.string().min(12).max(80), title: z.string().min(1).max(160) },
      }, async (input, context) => {
        try {
          return toolResponse(await delegateDraftTitle(bindings, requestActor(context), {...input, mode:'preview'}));
        } catch {
          return toolFailure();
        }
      });
      server.registerTool('wordpress_draft_title_apply', {
        description: 'Apply one independently approved unpublished WordPress post title change. Use the same request ID as the preview. Never publishes. Never retry an unverified result automatically.',
        annotations: {readOnlyHint: false, destructiveHint: true, idempotentHint: false, openWorldHint: false},
        _meta: scopedSchemes([DRAFT_TITLE_SCOPE]),
        inputSchema: { site_id: z.string().min(3).max(80), post_id: z.number().int().positive(),
          request_id: z.string().min(12).max(80), title: z.string().min(1).max(160) },
      }, async (input, context) => {
        try {
          return toolResponse(await delegateDraftTitle(bindings, requestActor(context), {...input, mode:'apply'}));
        } catch {
          return {isError:true, content:[{type:'text', text:'Draft update not verified. Do not retry automatically.'}]};
        }
      });
    }

    // Disabled in every checked-in deployment. These tools do not issue
    // scopes, create grants or approve edits; the private broker does not
    // accept arbitrary WordPress actions.
    if (managementAvailable(bindings)) {
      const inputSchema = {
        site_id: z.string().min(3).max(80),
        request_id: z.string().min(12).max(80),
        capability: z.enum(['file_text','elementor_heading','woocommerce_draft_name']),
        target: z.union([
          z.strictObject({path:z.string().min(1).max(220)}),
          z.strictObject({post_id:z.number().int().positive(),element_id:z.string().min(3).max(80)}),
          z.strictObject({product_id:z.number().int().positive()}),
        ]),
        value: z.string().max(16384),
      };
      server.registerTool('wordpress_management_preview', {
        description: 'Prepare an independently authorized staging-only change: one existing CSS/TXT/Markdown file, one existing draft Elementor heading, or one draft simple WooCommerce product name. Returns exact original and proposed values. Does not change WordPress; approval must occur outside MCP.',
        annotations: {readOnlyHint:false,destructiveHint:false,idempotentHint:false,openWorldHint:false},
        _meta: scopedSchemes(Object.values(CAPABILITIES).map(cap=>cap.scope)),
        inputSchema,
      }, async (input,context)=>{
        try{return toolResponse(await delegateManagement(bindings,requestActor(context),{...input,mode:'preview'}));}
        catch{return toolFailure();}
      });
      server.registerTool('wordpress_management_apply', {
        description: 'Apply exactly one separately owner-approved staging change using the identical preview request ID, capability, target and value. Verify via independent readback. Never publishes, runs code, changes payments or retries an uncertain outcome. Restoration requires a fresh preview and owner approval.',
        annotations: {readOnlyHint:false,destructiveHint:true,idempotentHint:false,openWorldHint:false},
        _meta: scopedSchemes(Object.values(CAPABILITIES).map(cap=>cap.scope)),
        inputSchema,
      },async (input,context)=>{
        try{return toolResponse(await delegateManagement(bindings,requestActor(context),{...input,mode:'apply'}));}
        catch{return {isError:true,content:[{type:'text',text:'Management write not verified. Do not retry automatically.'}]};}
      });
    }

    if (directDraftTitleAvailable(bindings)) {
      server.registerTool('wordpress_draft_title_direct', {
        description: 'Change the title of one existing unpublished post covered by a current standing administrator grant. Performs automatic backup, state check, write and independent readback through the private native port. Never publishes. Generate a stable unique request ID; do not retry an unverified outcome.',
        annotations: {readOnlyHint: false, destructiveHint: true, idempotentHint: false, openWorldHint: false},
        _meta: scopedSchemes([DIRECT_DRAFT_TITLE_SCOPE]),
        inputSchema: {site_id: z.string().min(3).max(80),post_id:z.number().int().positive(),
          request_id:z.string().min(12).max(80),title:z.string().min(1).max(160)},
      }, async (input, context) => {
        try {
          return toolResponse(await delegateDirectDraftTitle(bindings, requestActor(context), input));
        } catch {
          return {isError:true,content:[{type:'text',text:'Direct draft update unavailable or unverified. Do not retry automatically.'}]};
        }
      });
    }

    if (directManagementAvailable(bindings)) {
      server.registerTool('wordpress_management_direct', {
        description: 'Make one routine change under an existing exact, revocable standing website-owner grant: an approved existing CSS/TXT/Markdown file, a draft Elementor heading, or a simple draft WooCommerce product name. Automatically verifies recovery preparation, current state, native write and readback. Never publishes, executes arbitrary code or changes payments. Do not retry an unverified outcome.',
        annotations: {readOnlyHint:false,destructiveHint:true,idempotentHint:false,openWorldHint:false},
        _meta: scopedSchemes(Object.values(DIRECT_MANAGEMENT_SCOPES)),
        inputSchema: {
          site_id:z.string().min(3).max(80),request_id:z.string().min(12).max(80),
          capability:z.enum(['file_text','elementor_heading','woocommerce_draft_name']),
          target:z.union([
            z.strictObject({path:z.string().min(1).max(220)}),
            z.strictObject({post_id:z.number().int().positive(),element_id:z.string().min(3).max(80)}),
            z.strictObject({product_id:z.number().int().positive()}),
          ]),
          value:z.string().max(16384),
        },
      },async(input,context)=>{
        try{return toolResponse(await delegateDirectManagement(bindings,requestActor(context),input));}
        catch{return {isError:true,content:[{type:'text',text:'Direct management unavailable or unverified. Do not retry automatically.'}]};}
      });
    }

  }

  return server;
}


/**
 * Named private service entrypoint on this same Worker, not an HTTP route
 * or MCP tool. Bind ONLY from the accepted owner-consent controller.
 * Both methods independently validate the central token; the broker sees
 * only the exact challenge digest and never sees that token.
 */
export class SiteEnrollment extends WorkerEntrypoint {
  fetch() { return new Response(null,{status:404,headers:{'cache-control':'no-store'}}); }

  async reserve(accessToken,input) {
    return createPrivateEnrollment(this.env).reserve(accessToken,input);
  }

  async complete(accessToken,input) {
    return createPrivateEnrollment(this.env).complete(accessToken,input);
  }
}

// Bind separately from a reviewed, private browser controller only.
export class OutboundFirstSetup extends WorkerEntrypoint {
  async managementGrantPreview(accessToken,origin) { return createPrivateOutboundFirstSetup(this.env).managementGrantPreview(accessToken,origin); }
  async managementGrantConfirm(accessToken,origin,snapshot) { return createPrivateOutboundFirstSetup(this.env).managementGrantConfirm(accessToken,origin,snapshot); }
  fetch() { return new Response(null,{status:404,headers:{'cache-control':'no-store'}}); }
  async prepare(accessToken,origin,siteKey) { return createPrivateOutboundFirstSetup(this.env).prepare(accessToken,origin,siteKey); }
  async complete(accessToken,origin,proof,siteKey,recovery) { return createPrivateOutboundFirstSetup(this.env).complete(accessToken,origin,proof,siteKey,recovery); }
}

const handler = createMcpHandler(createServer, {
  route: '/mcp',
  corsOptions: false,
  // Protocol compatibility only, not an authorization change. Keep production strict.
  legacy: bindings.MCP_SERVER_URL===STAGING.resource&&bindings.AUTH_SERVER_URL===STAGING.issuer ? 'stateless' : 'reject',
});

const oauthResource = new OAuthResourceServer({
  resourceMetadata: {
    resource: bindings.MCP_SERVER_URL,
    authorization_servers: [bindings.AUTH_SERVER_URL],
  },
  requiredScopes: [READ_SCOPE],
  validateToken: (env) => env.AUTH_SERVER.validateToken,
  handler: {
    fetch(request, env, context) {
      if (!context.auth?.scope?.includes(READ_SCOPE)) {
        return insufficientScope(context.auth, [READ_SCOPE]);
      }
      return handler(request, env, context);
    },
  },
});

export default {
  async fetch(request,env,context) {
    if(isOutboundReadRoute(request))return handleOutboundReadHttp(request,env);
    if(isFileCanaryRoute(request))return handleFileCanaryHttp(request,env);
    if(isManagementReadRoute(request))return handleManagementReadHttp(request,env);
    const response=await oauthResource.fetch(request,env,context);
    // The pinned OAuth library derives discovery scopes from requiredScopes.
    // Advertise the enabled management scopes without making them a global
    // token requirement. An explicitly read-only token remains valid and
    // individual tools still demand their exact scopes and site consent.
    const optionalScopes=[...(fileCanaryReady(env)?[FILE_CANARY_SCOPE]:[]),...(managementReadReady(env)?[MANAGEMENT_READ_SCOPE]:[]),...(managementWriteReady(env)?[MANAGEMENT_WRITE_SCOPE]:[]),...(managementExecutionReady(env)?[...MANAGEMENT_EXECUTION_READ_SCOPES,MANAGEMENT_EXECUTION_SENSITIVE_SCOPE,MANAGEMENT_EXECUTION_SYSTEM_SCOPE]:[]),...(managementExecutionWriteReady(env)?MANAGEMENT_EXECUTION_WRITE_SCOPES:[])];
    if(managementExecutionReady(env)&&response.status===401&&!request.headers.has('authorization')&&
      ['GET','POST'].includes(request.method)&&request.url===STAGING.resource){
      const headers=new Headers(response.headers),challenge=headers.get('www-authenticate');
      // Missing-token discovery can offer normal management permissions. Leave
      // unrelated, sensitive and system-update capabilities to explicit tool
      // step-up, and leave invalid-token and insufficient-scope errors untouched.
      const offered=[...new Set([READ_SCOPE,...optionalScopes.filter(scope=>scope.startsWith('sites:management')&&
        ![MANAGEMENT_EXECUTION_SENSITIVE_SCOPE,MANAGEMENT_EXECUTION_SYSTEM_SCOPE].includes(scope))])];
      if(challenge?.includes('scope="'+READ_SCOPE+'"')&&!challenge.includes('error=')){
        headers.set('www-authenticate',challenge.replace('scope="'+READ_SCOPE+'"','scope="'+offered.join(' ')+'"'));
        return new Response(response.body,{status:response.status,headers});
      }
    }
    if(optionalScopes.length&&request.method==='GET'&&response.status===200&&
      request.url===new URL('/.well-known/oauth-protected-resource/mcp',STAGING.resource).href){
      const metadata=await response.json();
      const headers=new Headers(response.headers);
      headers.delete('content-length');
      return new Response(JSON.stringify({...metadata,scopes_supported:[...new Set([...metadata.scopes_supported,...optionalScopes])]}),
        {status:response.status,headers});
    }
    return response;
  },
};

export {ManagedSiteRead,PrivateSiteReadVault} from "./managed-private-vpc-worker.mjs";
