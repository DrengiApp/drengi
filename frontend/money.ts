import type {Asset,MoneyRow,Quotes} from './model'

export const power = (n:number) => 10n ** BigInt(n)
export function decimal(n:string|bigint, scale:number, compact=true) {
  const raw = String(n).replace(/^-/, '').padStart(scale+1,'0')
  const main = scale?raw.slice(0,-scale):raw
  let tail = scale?raw.slice(-scale):''
  if(compact) tail = tail.replace(/0+$/,'').padEnd(Math.min(scale,2),'0')
  return main + (tail?','+tail:'')
}
export function sums(rows:MoneyRow[]) {
  const v:Record<string,bigint>={}
  for (const r of rows) v[r.asset]=(v[r.asset]||0n)+BigInt(r.minor)
  return v
}
export function ratio(a:bigint,b:bigint,decimals=2) {
  if (!b) return '—'
  const value=decimal((a*power(decimals)+b/2n)/b,decimals)
  return decimals?value.replace(/,?0+$/,''):value
}
export function exchangeRate(from:bigint,a:Asset,to:bigint,b:Asset) {
  const x=from*power(b.scale), y=to*power(a.scale)
  return x>=y?'1 '+b.code+' ≈ '+ratio(x,y,7)+' '+a.code:'1 '+a.code+' ≈ '+ratio(y,x,7)+' '+b.code
}
export function convert(n:bigint, from:Asset, to:Asset, quotes:Quotes) {
  if(!n || from.id===to.id)return n
  const a=quotes[from.id], b=quotes[to.id]
  if(!a?.n || !b?.n)return null
  const num=(n<0n?-n:n)*BigInt(a.n)*BigInt(b.d)*power(to.scale)
  const den=BigInt(a.d)*BigInt(b.n)*power(from.scale)
  return (n<0n?-1n:1n)*((num+den/2n)/den)
}
export const share = (a:bigint,b:bigint) => b ? Number(a*10000n/b)/100 : 0
// Evaluate the four arithmetic operators as rational numbers, without eval or floats.
export function amount(input:string,scale:number, zero=false):bigint {
  const s=input.trim().replaceAll(' ','').replace(/[\u00a0\u202f]/g,'').replaceAll(',','.').replace(/×/g,'*').replace(/÷/g,'/')
  if (!s || s.length>100) throw Error('Введи сумму.')
  const tokens = s.match(/\d+(?:\.\d+)?|[+*/-]/g)
  if (!tokens || s!==tokens.join('') || tokens.length%2!==1) throw Error('Проверь выражение в сумме.')
  let sum=0n, div=1n, term=0n, den=1n
  for(let i=0;i<tokens.length;i+=2){
    const n=tokens[i], op=tokens[i-1]||'+'
    if(!/^\d/.test(n)||!'+-*/'.includes(op)) throw Error('Проверь выражение в сумме.')
    const [a,b='']=n.split('.')
    if(tokens.length===1 && b.length>scale) throw Error('Допустимо знаков после запятой — '+scale+'.')
    const x=BigInt(a+b), f=power(b.length)
    if(op==='*'){ term*=x; den*=f }
    else if(op==='/') {
      if(!x) throw Error('Делить на ноль нельзя.')
      term*=f; den*=x
    } else {
      sum=sum*den+term*div; div*=den
      term=op==='-'?-x:x; den=f
    }
  }
  const result=(sum*den+term*div)*power(scale), divisor=div*den
  if(result%divisor!==0n) throw Error('Нужна точная сумма. Уточни округление вручную.')
  const minor=result/divisor
  if(minor<0n||(!zero&&!minor)) throw Error('Сумма должна быть больше нуля.')
  if(minor>9223372036854775807n) throw Error('Слишком большая сумма.')
  return minor
}
