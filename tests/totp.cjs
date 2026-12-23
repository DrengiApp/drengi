// Independent authenticator for the temporary accounts in accounts.cjs and server.cjs.
const {createHmac}=require('node:crypto')
module.exports=function totp(secret,offset=0){
  if(!/^[A-Z2-7]{32}$/.test(secret))throw new Error('Expected a 160-bit Base32 key')
  const alphabet='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'
  const bits=[...secret].map(c=>alphabet.indexOf(c).toString(2).padStart(5,'0')).join('')
  const key=Buffer.from(bits.match(/.{8}/g).map(byte=>parseInt(byte,2)))
  const counter=Buffer.alloc(8)
  counter.writeBigUInt64BE(BigInt(Math.floor(Date.now()/30000)+offset))
  const mac=createHmac('sha1',key).update(counter).digest()
  const value=mac.readUInt32BE(mac[19]&15)&0x7fffffff
  return String(value%1000000).padStart(6,'0')
}
