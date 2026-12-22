import { test } from 'node:test'
import assert from 'node:assert/strict'
import { amount, decimal, ratio, exchangeRate, convert } from '../frontend/money.ts'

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
test('Valuation by exact ratios, including negative amounts and unavailable prices',()=>{
  const eur={id:'eur',scale:2}, btc={id:'btc',scale:8},usd={id:'usd',scale:2}
  const quotes={btc:{n:'40000',d:'125'},usd:{n:'100',d:'125'},eur:{n:'1',d:'1'}}
  assert.equal(convert(1000000000n,btc,eur,quotes),320000n)
  assert.equal(convert(-1000000000n,btc,usd,quotes),-400000n)
  assert.equal(convert(-2n,eur,usd,quotes),-3n)
  assert.equal(convert(9223372036854775807n,usd,eur,quotes),7378697629483820646n)
  assert.equal(convert(33n,eur,eur,{}),33n)
  assert.equal(convert(33n,eur,usd,{}),null)
  assert.equal(convert(0n,btc,eur,{}),0n)
})
