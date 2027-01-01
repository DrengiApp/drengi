import { test } from 'node:test'
import assert from 'node:assert/strict'
import { amount, decimal, ratio, exchangeRate } from '../frontend/money.ts'

test('Exact amounts, expressions, scale and display',()=>{
  for(const [s,scale,n] of [
    ['1,23',2,123n],['12.1234567',7,121234567n],['0,00000001',8,1n],
    ['2+3*4-7/2',2,1050n],['5×2+12÷4',0,13n],['1 123,45',2,112345n],
    ['0.000000000000000001',18,1n],['92233720368547758,07',2,9223372036854775807n]
  ]){
    assert.equal(amount(s,scale),n)
    assert.equal(amount(decimal(n,scale),scale),n)
  }
  for (const v of ['1/3','1/0','2e6','0','0,001','(2+1)','1+-1','12/','-1','1-3','92233720368547758.08'])
    assert.throws(()=>amount(v,2))
  assert.equal(ratio(100n,1n),'100')
  assert.equal(ratio(1n,3n,5),'0,33333')
  assert.equal(ratio(1n,2n,1),'0,5')
  assert.equal(exchangeRate(300000000n,{code:'EURMTL',scale:7},3000n,{code:'EUR',scale:2}),'1 EUR ≈ 1 EURMTL')
})
