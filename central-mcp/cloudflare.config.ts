import { bindings, defineConfig, exports as workerExports } from "cf/config";
import {STAGING, PRODUCTION, isStagingMode, stagingRegistry, privateVpcForExistingApp } from "./staging-config.mjs";

import { outboundPilot, outboundFileCanary, outboundManagement } from "./outbound-pilot-config.mjs";

export default defineConfig(({ mode, isPreview }) => {
  const staging = isStagingMode(mode, isPreview);
  const productionRegistry = "23eaa16d-61f1-4c69-bf15-fb189fee6e7d";
  const vpc = privateVpcForExistingApp(process.env,staging,productionRegistry);
  const pilot = outboundPilot(process.env,staging,productionRegistry,vpc);
  const management = outboundManagement(process.env,staging,pilot);
  const fileCanary = outboundFileCanary(process.env,staging,pilot);
  const wake = process.env.CENTRAL_OUTBOUND_WAKE_ENABLED ?? 'false';
  if (!['true','false'].includes(wake) || (wake==='true'&&(!staging||!pilot||!management.executionRead||
      management.executionOrigin!=='https://test.vroomrijscholen.nl'||management.productionOrigin!==undefined)))
    throw new Error('Outbound wake requires the exact isolated staging execution profile');
  return {
  worker: {
    name: staging ? STAGING.resourceName : "webactueel-central-mcp",
    entrypoint: "./src/worker.mjs",
    compatibilityDate: "2026-11-22",
    compatibilityFlags: ["nodejs_compat", "global_fetch_strictly_public"],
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
    ...(staging||vpc?{exports:{PrivateSiteReadVault:workerExports.durableObject({storage:'sqlite'})}}:{}),
    env: {
      ...(pilot?{
        OUTBOUND_READ_ENABLED:bindings.text('1'),
        OUTBOUND_FIRST_SETUP_ENABLED:bindings.text('1'),
        OUTBOUND_FIRST_BROWSER_CLIENT_ID:bindings.text(pilot.client),
        OUTBOUND_FIRST_TENANT:bindings.text(STAGING.tenant),
        OUTBOUND_FIRST_OWNER:bindings.text(pilot.owner),
        OUTBOUND_FIRST_SERVER_PUBLIC_KEY:bindings.text(pilot.serverKey),
        OUTBOUND_READ_LIMIT:bindings.rateLimit({namespace:String(pilot.rate),simple:{limit:20,period:60}}),
        OUTBOUND_READ_JOB_SIGNER:bindings.secretsStoreSecret({storeId:pilot.store,secretName:pilot.signer}),
        OUTBOUND_READ_RESULT_KEY:bindings.secretsStoreSecret({storeId:pilot.store,secretName:pilot.result}),
      }:{}),
      ...(wake==='true'?{OUTBOUND_WAKE_ENABLED:bindings.text('1')}:{}),
      ...(management.read?{OUTBOUND_MANAGEMENT_READ_ENABLED:bindings.text('1')}:{}),
      ...(management.write?{OUTBOUND_MANAGEMENT_WRITE_ENABLED:bindings.text('1')}:{}),
      ...(management.executionRead?{OUTBOUND_MANAGEMENT_EXECUTION_ENABLED:bindings.text('1'),OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN:bindings.text(management.executionOrigin)}:{}),
      ...(management.additionalOrigins?{OUTBOUND_MANAGEMENT_ADDITIONAL_ORIGINS:bindings.text(management.additionalOrigins)}:{}),
      ...(management.productionOrigin?{OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN:bindings.text(management.productionOrigin)}:{}),
      ...(management.executionWrite?{OUTBOUND_MANAGEMENT_EXECUTION_WRITE_ENABLED:bindings.text('1')}:{}),
      ...(fileCanary.enabled?{OUTBOUND_FILE_CANARY_ENABLED:bindings.text('1'),OUTBOUND_FILE_CANARY_ORIGIN:bindings.text(fileCanary.origins),OUTBOUND_FILE_CANARY_SUCCESSOR_ENABLED:bindings.text(fileCanary.successor?'1':'0')}:{}),
      ...(vpc?{
        SITE_ENROLLMENT_ENABLED:bindings.text('1'),
        ...(vpc.profile?{SITE_ENROLLMENT_PROFILE:bindings.text(vpc.profile),SITE_ENROLLMENT_CLIENT_ID:bindings.text(vpc.client)}:{}),
        SITE_PRIVATE_VPC_ENABLED:bindings.text('1'),
        ...(vpc.origins?{SITE_ENROLLMENT_ORIGINS:bindings.text(JSON.stringify(vpc.origins))}:{SITE_ENROLLMENT_ORIGIN:bindings.text(vpc.origin)}),
        SITE_READ_BROKER:bindings.worker({worker:STAGING.resourceName,exportName:'ManagedSiteRead'}),
        SITE_PRIVATE_VAULT:bindings.durableObject({worker:STAGING.resourceName,exportName:'PrivateSiteReadVault'}),
        SITE_PRIVATE_EGRESS:bindings.vpcService({id:vpc.service}),
        SITE_PRIVATE_VAULT_KEY:bindings.secretsStoreSecret({storeId:vpc.storeId,secretName:vpc.vault}),
        SITE_PRIVATE_EGRESS_KEY:bindings.secretsStoreSecret({storeId:vpc.storeId,secretName:vpc.egress}),
      }:{}),
      ...(management.profile?{OUTBOUND_MANAGEMENT_PROFILE:bindings.text(management.profile)}:{}),
      DEPLOYMENT_MODE: bindings.text(staging ? 'staging' : 'production'),
      AUTH_SERVER_URL: bindings.text(staging ? STAGING.issuer : PRODUCTION.issuer),
      MCP_SERVER_URL: bindings.text(staging ? STAGING.resource : PRODUCTION.resource),
      AUTH_SERVER: bindings.worker({ worker: staging ? STAGING.authName : "webactueel-central-auth" }),
      REGISTRY: bindings.d1({
        name: (pilot || vpc?.registryId) ? "webactueel-wordpress-live-read" : staging ? "webactueel-central-mcp-registry-staging" : "webactueel-central-mcp-registry",
        id: pilot?.registry ?? vpc?.registryId ?? (staging ? stagingRegistry(process.env, productionRegistry) : productionRegistry),
      }),
    },
  },
  };
});
