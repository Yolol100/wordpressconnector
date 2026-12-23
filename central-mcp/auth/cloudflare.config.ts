import {bindings, defineConfig} from 'cf/config';
import {STAGING, PRODUCTION, isStagingMode, stagingAuth, stagingRegistry, privateVpcForExistingApp} from '../staging-config.mjs';
import {HOSTING_STAGING_RESOURCE} from './src/hosting-resource-policy.mjs';

import {outboundPilot,outboundFileCanary,outboundManagement} from "../outbound-pilot-config.mjs";

export default defineConfig(({mode, isPreview}) => {
  const staging = isStagingMode(mode, isPreview);
  const protectedRegistryId = '23eaa16d-61f1-4c69-bf15-fb189fee6e7d';
  const vpc = privateVpcForExistingApp(process.env,staging,protectedRegistryId);
  const pilot = outboundPilot(process.env,staging,protectedRegistryId,vpc);
  const management = outboundManagement(process.env,staging,pilot);
  const fileCanary = outboundFileCanary(process.env,staging,pilot);
  const hostingEnabled = process.env.CENTRAL_STAGING_HOSTING_RESOURCE_ENABLED === 'true';
  if(hostingEnabled&&!staging)throw new Error('Hosting resource is staging only');
  const reviewFlag=process.env.CENTRAL_STAGING_LEADSCANNER_REVIEW_ENABLED;
  if(reviewFlag!==undefined&&reviewFlag!=='true'&&reviewFlag!=='false')throw new Error('Invalid Leadscanner review switch');
  if(reviewFlag==='true'&&!staging)throw new Error('Leadscanner review capability is staging only');
  const reviewClient=process.env.CENTRAL_STAGING_LEADSCANNER_REVIEW_CLIENT_ID;
  let reviewClientUrl;
  try { if(reviewClient) reviewClientUrl=new URL(reviewClient); } catch { reviewClientUrl=undefined; }
  if(reviewFlag==='true'&&(!reviewClientUrl||reviewClientUrl.protocol!=='https:'||!reviewClientUrl.hostname||
    reviewClientUrl.username||reviewClientUrl.password||reviewClientUrl.port||reviewClientUrl.search||
    reviewClientUrl.hash||reviewClientUrl.pathname==='/'))throw new Error('Dedicated Leadscanner review client ID required');
  if(reviewFlag!=='true'&&reviewClient!==undefined)throw new Error('Leadscanner review client configured while disabled');
  const productionKvId = '9112d5d0c4b34e0ba8e28ae6737506e4';
  const productionClientId = 'Ov23li4w6NyZWDQ5kEa0';
  const selected = staging ? stagingAuth(process.env, productionKvId, productionClientId) : {
    kvId: productionKvId, clientId: productionClientId, userId: '22932777',
  };
  return {
  worker: {
    name: staging ? STAGING.authName : 'webactueel-central-auth',
    entrypoint: './src/worker.mjs',
    compatibilityDate: '2026-11-22',
    compatibilityFlags: ['nodejs_compat', 'global_fetch_strictly_public'],
    observability: {
      enabled: true,
      headSamplingRate: 0.1,
      redactQueryString: true,
      logs: {
        enabled: true,
        headSamplingRate: 0.1,
        invocationLogs: true,
        // Avoid persisted log ingestion until retention and cost are approved.
        persist: false,
      },
      traces: {
        enabled: true,
        headSamplingRate: 0.05,
        // Avoid persisted trace ingestion until retention and cost are approved.
        persist: false,
      },
    },
    env: {
      ...(pilot?{
        OUTBOUND_FIRST_BROWSER_ENABLED:bindings.text('1'),
        OUTBOUND_FIRST_SERVER_PUBLIC_KEY:bindings.text(pilot.serverKey),
        OUTBOUND_FIRST_BROWSER_CLIENT_ID:bindings.text(pilot.client),
        SITE_RETIRED_ENROLLMENT_CLIENT_IDS:bindings.text(JSON.stringify(pilot.retiredClients)),
        OUTBOUND_FIRST_BROWSER_SESSIONS:bindings.d1({name:'webactueel-wordpress-live-read',id:pilot.registry}),
        OUTBOUND_FIRST_BROWSER_LIMIT:bindings.rateLimit({namespace:String(pilot.rate),simple:{limit:20,period:60}}),
        OUTBOUND_FIRST_BROWSER_KEY:bindings.secretsStoreSecret({storeId:pilot.store,secretName:pilot.browser}),
        OUTBOUND_FIRST_SETUP:bindings.worker({worker:STAGING.resourceName,exportName:'OutboundFirstSetup'}),
      }:{}),
      ...(management.read?{OUTBOUND_MANAGEMENT_READ_ENABLED:bindings.text('1'),OUTBOUND_MANAGEMENT_READ_CLIENT_ID:bindings.text(management.client)}:{}),
      ...(management.write?{OUTBOUND_MANAGEMENT_WRITE_ENABLED:bindings.text('1'),OUTBOUND_MANAGEMENT_WRITE_CLIENT_ID:bindings.text(management.client)}:{}),
      ...(management.executionRead?{OUTBOUND_MANAGEMENT_EXECUTION_ENABLED:bindings.text('1'),OUTBOUND_MANAGEMENT_EXECUTION_CLIENT_ID:bindings.text(management.client),OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN:bindings.text(management.executionOrigin)}:{}),
      ...(management.additionalOrigins?{OUTBOUND_MANAGEMENT_ADDITIONAL_ORIGINS:bindings.text(management.additionalOrigins)}:{}),
      ...(management.productionOrigin?{OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN:bindings.text(management.productionOrigin)}:{}),
      ...(management.executionWrite?{OUTBOUND_MANAGEMENT_EXECUTION_WRITE_ENABLED:bindings.text('1')}:{}),
      ...(fileCanary.enabled?{OUTBOUND_FILE_CANARY_ENABLED:bindings.text('1'),OUTBOUND_FILE_CANARY_CLIENT_ID:bindings.text(fileCanary.client)}:{}),
      ...(vpc?{
        SITE_ENROLLMENT_ENABLED:bindings.text('1'),
        ...(vpc.profile?{SITE_ENROLLMENT_PROFILE:bindings.text(vpc.profile)}:{}),
        ...(vpc.retired?{SITE_RETIRED_ENROLLMENT_CLIENT_ID:bindings.text(vpc.retired)}:{}),
        ...(vpc.origins?{SITE_ENROLLMENT_ORIGINS:bindings.text(JSON.stringify(vpc.origins))}:{SITE_ENROLLMENT_ORIGIN:bindings.text(vpc.origin)}),
        SITE_ENROLLMENT_CLIENT_ID:bindings.text(vpc.client),
        SITE_ENROLLMENT_KEY:bindings.secretsStoreSecret({storeId:vpc.storeId,secretName:vpc.enrollment}),
        SITE_ENROLLMENT:bindings.worker({worker:STAGING.resourceName,exportName:'SiteEnrollment'}),
        SITE_READ_BROKER:bindings.worker({worker:STAGING.resourceName,exportName:'ManagedSiteRead'}),
        SITE_ENROLLMENT_SESSIONS:bindings.d1({name:vpc.registryId?'webactueel-wordpress-live-read':'webactueel-central-mcp-registry-staging',
          id:vpc.registryId??stagingRegistry(process.env,protectedRegistryId)}),
      }:{}),
      OAUTH_KV: bindings.kv({id: selected.kvId}),
      ISSUER: bindings.text(staging ? STAGING.issuer : PRODUCTION.issuer),
      MCP_SERVER_URL: bindings.text(staging ? STAGING.resource : PRODUCTION.resource),
      ...(management.profile?{OUTBOUND_MANAGEMENT_PROFILE:bindings.text(management.profile)}:{}),
      DEPLOYMENT_MODE: bindings.text(staging ? 'staging' : 'production'),
      ...(hostingEnabled?{HMP_ENABLE_HOSTING_RESOURCE:bindings.text('true'),HMP_HOSTING_RESOURCE:bindings.text(HOSTING_STAGING_RESOURCE)}:{}),
      ...(reviewFlag==='true'?{LEADSCANNER_REVIEW_ENABLED:bindings.text('1'),LEADSCANNER_REVIEW_CLIENT_ID:bindings.text(reviewClient)}:{}),
      TENANT_ID: bindings.text(staging ? STAGING.tenant : 'team-webactueel'),
      GITHUB_ALLOWED_USER_ID: bindings.text(selected.userId),
      GITHUB_CLIENT_ID: bindings.text(selected.clientId),
      GITHUB_CLIENT_SECRET: bindings.secretsStoreSecret({
        storeId: '7a6cddd59ea6486380347454d35f98f4',
        secretName: staging ? STAGING.secretName : 'central-auth-github-oauth-secret',
      }),
    },
  },
  };
});
