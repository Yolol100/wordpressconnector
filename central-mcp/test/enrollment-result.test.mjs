import assert from 'node:assert/strict';
import test from 'node:test';
import {finishEnrollmentFixture} from '../enrollment-result.mjs';

async function run({verified=true, fail=false, exit}={}) {
  const log=[];
  const code=await finishEnrollmentFixture({
    verified,
    steps:[
      ['worker',async()=>{log.push('worker');if(fail)throw new Error('not printed');}],
      ['vault',()=>log.push('vault')],
      ['directory',()=>log.push('directory')],
    ],
    incomingExit:()=>exit,
    info:s=>log.push(s),
    error:s=>log.push(s),
  });
  return {code,log};
}
test('fixture only emits PASS after successful cleanup and process state',async()=>{
  assert.deepEqual(await run(),{code:0,log:['worker','vault','directory','ENROLLMENT_FIXTURE_REMOVED','ENROLLMENT_RUNTIME_PASS']});
});
test('every fixture cleanup still runs when disposing a Worker fails',async()=>{
  assert.deepEqual(await run({fail:true}),{code:1,log:['worker','ENROLLMENT_CLEANUP_FAIL worker','vault','directory']});
});
test('failed assertions or a pre-existing nonzero exit never emit PASS',async()=>{
  for(const options of [{verified:false},{exit:1}]){
    const r=await run(options);
    assert.equal(r.code,1);
    assert.ok(r.log.includes('ENROLLMENT_FIXTURE_REMOVED'));
    assert.ok(!r.log.includes('ENROLLMENT_RUNTIME_PASS'));
  }
});
