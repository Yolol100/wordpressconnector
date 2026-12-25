import {STAGING,PRODUCTION,managementExecutionOriginAllowed} from '../staging-config.mjs';

export function managementEnvironment(env){
 if(env?.DEPLOYMENT_MODE==='staging')return STAGING;
 if(env?.DEPLOYMENT_MODE!=='production'||env.OUTBOUND_MANAGEMENT_PROFILE!=='owner-v1'||
    env.AUTH_SERVER_URL!==PRODUCTION.issuer||env.MCP_SERVER_URL!==PRODUCTION.resource||
    env.OUTBOUND_FIRST_TENANT!=='team-webactueel'||!env.OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN||
    !managementExecutionOriginAllowed(env.OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN,env.OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN))return null;
 return {...PRODUCTION,tenant:'team-webactueel'};
}
