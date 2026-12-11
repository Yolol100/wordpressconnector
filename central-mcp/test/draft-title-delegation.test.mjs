import assert from 'node:assert/strict';
import test from 'node:test';
import {delegateDraftTitle, draftTitleAvailable} from '../src/draft-title-delegation.mjs';

const origin='https://site.example.org';
const actor={verified:true,tenantId:'team-alpha',subject:'owner-alpha',scopes:['sites:read','sites:draft-title']};
const args={site_id:'site-alpha',post_id:123,request_id:'request-alpha01',title:'Draft change',mode:'preview'};
function fixture() {
  let active=true;
  const calls=[];
  const env={SITE_DRAFT_TITLE_ENABLED:'1',SITE_DRAFT_TITLE_ORIGIN:origin,
    SITE_DRAFT_TITLE_BROKER:{async draftTitle(req) {
      calls.push(req);
      const {mode,title,...id}=req;
      return {...id,state:mode==='apply'?'verified':'preview'};
    }},
    REGISTRY:{prepare(){return {bind(...p){return {async all(){
      const valid=p.join(',')==='team-alpha,owner-alpha,site-alpha';
      return {success:true,results:valid&&active?[{
        id:'site-alpha',tenant_id:'team-alpha',subject:'owner-alpha',canonical_origin:origin,label:'Example',
        status:'active',origin_verified:1,revoked_at:null,read_granted:1,grant_revoked_at:null,
      }]:[]};
    }};}};}},
  };
  return {env,calls,revoke:()=>{active=false;}};
}

test('binding is disabled by default; origin must be exactly canonical',()=>{
  const {env}=fixture();
  assert.equal(draftTitleAvailable({}),false);
  assert.equal(draftTitleAvailable({...env,SITE_DRAFT_TITLE_ORIGIN:origin+'/'}),false);
  assert.equal(draftTitleAvailable(env),true);
});
test('only the private broker gets the exact bounded draft request',async()=>{
  const {env,calls}=fixture();
  const result=await delegateDraftTitle(env,actor,args);
  assert.deepEqual(result,{state:'preview',post_id:123,request_id:args.request_id});
  assert.deepEqual(calls,[{tenant_id:actor.tenantId,subject:actor.subject,origin,...args}]);
  assert.equal((await delegateDraftTitle(env,actor,{...args,mode:'apply'})).state,'verified');
});
test('read-only grant and unbound writes never reach the broker',async()=>{
  const {env,calls}=fixture();
  await assert.rejects(delegateDraftTitle(env,{...actor,scopes:['sites:read']},args));
  await assert.rejects(delegateDraftTitle({...env,SITE_DRAFT_TITLE_BROKER:null},actor,args));
  assert.deepEqual(calls,[]);
});
test('site ID and URL cannot be overridden and unknown fields fail closed',async()=>{
  const {env,calls}=fixture();
  await assert.rejects(delegateDraftTitle(env,actor,{...args,origin:'https://other.example.org'}));
  await assert.rejects(delegateDraftTitle(env,actor,{...args,site_id:'site-other'}));
  await assert.rejects(delegateDraftTitle(env,actor,{...args,status:'publish'}));
  await assert.rejects(delegateDraftTitle(env,actor,{...args,title:'<p>markup</p>'}));
  await assert.rejects(delegateDraftTitle({...env,SITE_DRAFT_TITLE_ORIGIN:'https://other.example.org'},actor,args));
  assert.deepEqual(calls,[]);
});
test('revocation after dispatch suppresses the result without retrying',async()=>{
  const f=fixture();
  const cb=f.env.SITE_DRAFT_TITLE_BROKER.draftTitle;
  f.env.SITE_DRAFT_TITLE_BROKER.draftTitle=async req=>{const v=await cb(req);f.revoke();return v;};
  await assert.rejects(delegateDraftTitle(f.env,actor,{...args,mode:'apply'}),/outcome unverified/);
  assert.equal(f.calls.length,1);
});
test('wrong response ids or additional fields never become verified success',async()=>{
  for (const mod of [{request_id:'wrong-id'},{content:'must stay private'}]) {
    const f=fixture();
    const cb=f.env.SITE_DRAFT_TITLE_BROKER.draftTitle;
    f.env.SITE_DRAFT_TITLE_BROKER.draftTitle=async req=>({...await cb(req),...mod});
    await assert.rejects(delegateDraftTitle(f.env,actor,{...args,mode:'apply'}),/outcome unverified/);
    assert.equal(f.calls.length,1);
  }
});
