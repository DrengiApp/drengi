import {test} from 'node:test'
import assert from 'node:assert/strict'
import {startSync} from '../frontend/sync.ts'

function setup(t,check){
  t.mock.timers.enable({apis:['Date','setTimeout']})
  t.mock.method(Math,'random',()=>0.5)
  globalThis.window=globalThis
  globalThis.document=new EventTarget()
  const stop=startSync(check)
  t.after(()=>{stop();delete globalThis.document;delete globalThis.window})
  const tick=async ms=>{t.mock.timers.tick(ms)}
  function visibility(hidden){
    document.hidden=hidden
    document.dispatchEvent(new Event('visibilitychange'))
  }
  return {tick,visibility,stop}
}

test('Staggered start, idle slowdown, prompt activity and a single check on return',async t=>{
  const calls=[]
  const {tick,visibility,stop}=setup(t,async ({resume,long})=>calls.push([Date.now(),resume,long]))
  await tick(16499)
  assert.equal(calls.length,0)
  await tick(1)
  for(let i=0;i<3;i++)await tick(15000)
  assert.equal(calls.length,4)
  await tick(59999)
  assert.equal(calls.length,4)
  await tick(1)
  for(let i=0;i<3;i++)await tick(60000)
  await tick(119999)
  assert.equal(calls.length,8)
  await tick(1)
  await tick(20000)
  document.dispatchEvent(new Event('pointerdown'))
  document.dispatchEvent(new Event('keydown'))
  await tick(0)
  assert.equal(calls.length,10)
  await tick(15000)
  assert.equal(calls.length,11)
  visibility(true)
  await tick(300000)
  assert.equal(calls.length,11)
  visibility(false)
  await tick(0)
  assert.deepEqual(calls.at(-1),[Date.now(),true,true])
  visibility(true)
  await tick(500)
  visibility(false)
  assert.deepEqual(calls.at(-1),[Date.now(),true,false])
  stop()
  await tick(120000)
  assert.equal(calls.length,13)
})

test('Slow check cannot overlap, hidden tab aborts, errors back off and recovery resumes polling',async t=>{
  let calls=0,first,fail=true
  const retries=[]
  const {tick,visibility}=setup(t,async ({signal,retry})=>{
    retries.push(retry)
    if(++calls===1){
      first=signal
      await new Promise(resolve=>signal.addEventListener('abort',resolve))
    }else if(fail)throw Error('offline')
  })
  await tick(16500)
  visibility(false)
  assert.equal(calls,1)
  visibility(true)
  assert.ok(first.aborted)
  visibility(false)
  await tick(0)
  for(const delay of [30000,60000,120000,120000]){
    const before=calls
    await tick(delay-1)
    document.dispatchEvent(new Event('keydown'))
    assert.equal(calls,before)
    await tick(1)
    assert.equal(calls,before+1)
  }
  fail=false
  await tick(119999)
  document.dispatchEvent(new Event('wheel'))
  await tick(1)
  await tick(15000)
  assert.equal(calls,8)
  assert.deepEqual(retries,[false,false,true,true,true,true,true,false])
})
