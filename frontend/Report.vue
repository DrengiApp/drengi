<script setup lang="ts">
import {destination,initial as seed,preference,reportPosition,useView} from './navigation'
import {computed,ref,watch} from 'vue'
import {addDays,closePeriod,displayAsset,exceptionTags,formatDay,hidden,iso,label,path,prefs,unitOptions,units,viewZone as zone,type Filters as Query} from './model'
import {initialPeriod} from './periods'
import {exceptionLabels,useFilters} from './useFilters'
import {useData} from './useData'
import {share,ratio} from './money'
import {treeLevels} from './tree'
import RateMode from './RateMode.vue'
import Filters from './Filters.vue'
import BulkActions from './BulkActions.vue'
import TableExport from './TableExport.vue'
import Picker from './Picker.vue'
import Money from './Money.vue'
import ExcludedAmount from './ExcludedAmount.vue'
import Icon from './Icon.vue'
import Notice from './Notice.vue'
const p=defineProps<{initial?:Partial<Query>}>()
const {target,mode:initialMode,...initial}=p.initial||{}
const currentRates=ref(initialMode?initialMode==='current':prefs.reportCurrent)
watch(currentRates,v=>prefs.reportCurrent=v)
const choice=ref(target||'')
const f=ref<Query>(initialPeriod(initial))
const filters=useFilters(f)
const include=ref(!!seed.value.include)
const canExclude=computed(()=>exceptionTags.value.length>0&&!f.value.exceptions&&!exceptionTags.value.includes(f.value.tag||''))
const exceptions=computed<Query['exceptions']>(()=>canExclude.value&&!include.value?'exclude':f.value.exceptions)
const currency=computed(()=>displayAsset(choice.value||prefs.reportUnit))
function selectCurrency(id:string){choice.value='';prefs.reportUnit=id}
const step=computed(()=>{
  const span=(Date.parse(f.value.to)-Date.parse(f.value.from))/86400000
  return span>1096?'year':span>=42?'month':'day'
})
const query=computed(()=>filters.value.value?{
  ...filters.value.value,exceptions:exceptions.value,step:step.value,tree:true,target:currency.value,mode:currentRates.value?'current':'historical'
} as const:null)
const {data,loading,error}=useData('report',()=>query.value,95)
const excluded=computed(()=>data.value?.excluded)
// Don't add a visible filter to the journal when the report left nothing out.
const selection=computed(()=>data.value&&!excluded.value?f.value.exceptions:exceptions.value)
const mode=ref<'expense'|'income'>(seed.value.section||'expense')
const byAccount=preference('reportByAccount',seed.value.byAccount)
const selectionFilters=computed(()=>({...f.value,target:currency.value,mode:currentRates.value?'current' as const:'historical' as const}))
useView(()=>({filters:selectionFilters.value,section:mode.value,byAccount:byAccount.value,include:include.value}))
const selected=ref('')
watch([f,zone],()=>{selected.value=''}, {deep:true})
type Pair={expense:bigint;income:bigint}
function caption(k:string,axis=false){
  if(k.length===4)return k
  if(k.length===10)return axis?String(+k.slice(8)):formatDay(k,true)
  const d=new Date(k+'-01T12:00Z')
  return d.toLocaleString('ru',{month:axis?'short':'long',year:axis?undefined:'numeric',timeZone:'UTC'}).replace(/\.| г/g,'')
}
const expanded=ref(new Set<string>())
function toggle(id:string){
  if(expanded.value.has(id))expanded.value.delete(id)
  else expanded.value.add(id)
}
const breakdown=computed(()=>{
  const groups=new Map<string,bigint>()
  const buckets=new Map<string,Pair>()
  const totals={expense:0n,income:0n,exchange:0n,transfer:0n}
  let max=1n
  const target=mode.value
  for(const row of data.value?.groups||[]){
    const {kind,period,account}=row
    if(kind==='transfer'||kind==='exchange'){
      totals[kind]+=BigInt(row.minor)
      continue
    }
    const v=BigInt(row.minor)*(kind==='expense'?-1n:1n)
    totals[kind]+=v
    const pair=buckets.get(period)||{income:0n,expense:0n}
    pair[kind]+=v
    if(max<pair[kind])max=pair[kind]
    buckets.set(period,pair)
    if(kind===target && byAccount.value)groups.set(account,(groups.get(account)||0n)+v)
  }
  // Direct postings to a parent are a separate leaf when the branch is expanded.
  const totalsById=new Map(groups)
  const children=new Map<string,string[]>([['',[...groups.keys()]]])
  if(!byAccount.value)for(const row of data.value?.tree||[]){
    if(row.kind!==target)continue
    const sign=target==='expense'?-1n:1n,parent=row.parent||''
    totalsById.set(row.ref,BigInt(row.minor)*sign)
    if(row.direct!==null)groups.set(row.ref,BigInt(row.direct)*sign)
    if(!children.has(parent))children.set(parent,[])
    children.get(parent)!.push(row.ref)
  }
  const parts:{id:string;n:bigint;w:number;direct:boolean;folder:boolean;guides:boolean[];tone:number}[]=[]
  function build(parent:string,ancestors:boolean[]=[],color?:number){
    const rows=(children.get(parent)||[]).map(id=>({id,n:totalsById.get(id)!,direct:false}))
    if(parent&&groups.has(parent))rows.push({id:parent,n:groups.get(parent)!,direct:true})
    rows.sort((a,b)=>a.n===b.n?0:a.n>b.n?-1:1)
    rows.forEach(({id,n,direct},i)=>{
      const guides=parent?[...ancestors,i<rows.length-1]:[]
      const folder=!direct&&children.has(id), tone=color??i%6
      parts.push({id,n,direct,folder,guides,tone,w:share(n,totals[target])})
      if(folder&&expanded.value.has(id))build(id,guides,tone)
    })
  }
  build('')
  const bars=[]
  if(buckets.size){
    let from=f.value.from
    // Skip years preceding the first entry when showing the full history.
    if(step.value==='year' && from==='1900-01-01')from=buckets.keys().next().value!+'-01-01'
    while(from<=f.value.to){
      const k=from.slice(0,{day:10,month:7,year:4}[step.value])
      const end=closePeriod(k), to=end>f.value.to?f.value.to:end
      const nums=buckets.get(k)||{expense:0n,income:0n}
      bars.push({k,from,to,...nums,h1:share(nums.expense,max),h2:share(nums.income,max)})
      from=addDays(to,1)
    }
  }
  return {totals,parts,bars,max,levels:treeLevels(parts)}
})
const current=computed(()=>breakdown.value.bars.find(b=>b.k===selected.value)||
  breakdown.value.bars.findLast(b=>b.expense||b.income))
const stepTitle=computed(()=>({day:'По дням',month:'По месяцам',year:'По годам'})[step.value])
const total=computed(()=>breakdown.value.totals)
const fullDifference=computed(()=>{
  const amounts=excluded.value
  if(!amounts||amounts.income===null||amounts.expense===null||data.value?.missing.length)return null
  return total.value.income-total.value.expense+BigInt(amounts.income||0)+BigInt(amounts.expense||0)
})
const limit=ref(10)
watch([mode,byAccount,f],()=>{limit.value=10;expanded.value.clear()},{deep:true})
const position=reportPosition(()=>({limit:limit.value,expanded:[...expanded.value],selected:selected.value}))
if(position){
  limit.value=position.limit
  expanded.value=new Set(position.expanded)
  selected.value=position.selected
}
function journal(q:Partial<Query>={}){
  const result={...selectionFilters.value,exceptions:selection.value,...q}
  if(q.from){
    delete result.preset
    if(q.from!==f.value.from)delete result.since
    else if(result.after)result.since=result.after
    delete result.after
  }
  return destination('journal',result)
}
function openItem(id:string,direct=false){
  return journal(byAccount.value?{account:id,kind:mode.value}:{ref:id,kind:mode.value,exactRef:direct})
}
function reset(){include.value=false;f.value=initialPeriod()}
</script>
<template>
  <section class="workspace" :aria-busy="loading">
    <div class="panel report-head">
      <Filters v-model="f" report>
        <template #title><h2>Отчёты</h2></template>
        <template #actions>
          <button class="link muted" @click="reset">Сбросить</button>
          <a class="link" v-bind="journal()">В журнал<Icon name="next" :size="15"/></a>
          <TableExport view="report" :query="query&&{...query,exceptions:selection,byAccount}" :data="data" :loading="loading" :error="filters.error||error"/>
          <BulkActions :filter="filters.value&&{...filters.value,exceptions:selection}" :disabled="loading||(!data?.groups.length&&!data?.missing.length)"/>
        </template>
        <Picker :model-value="currency" @pick="selectCurrency" :options="unitOptions" label="Валюта отчёта" small/>
        <RateMode v-model="currentRates"/>
        <label v-if="canExclude&&(excluded||include)" class="inline"><input type="checkbox" v-model="include">Учитывать исключительные операции</label>
      </Filters>
      <button v-if="f.exceptions" class="chip" @click="delete f.exceptions">{{exceptionLabels[f.exceptions]}}<Icon name="close" :size="13"/></button>
      <Notice :error="filters.error||error" :empty="!data?.groups.length&&!data?.missing.length&&!excluded" :loading="loading"/>
      <details v-if="data?.missing.length" class="missing">
        <summary>Неполный итог · нет курса {{data.missing.map(r=>units[r.asset].code).join(', ')}}</summary>
        <div v-for="m of data.missing" :key="m.asset" class="between wrap">
          <span>{{units[m.asset].code}} · {{iso(m.first)}}{{m.first!==m.last?' – '+iso(m.last):''}} · строк без оценки — {{m.n}}</span>
          <a class="link" v-bind="destination('catalog',{tab:'asset',from:m.first,asset:m.asset})">К курсам<Icon name="next" :size="14"/></a>
        </div>
      </details>

    </div>
    <template v-if="data?.groups.length||excluded">
      <div class="stats">
        <div class="panel" v-for="(name,k) of {expense:'Расходы',income:'Доходы'}" :key="k">
          <a class="stat-main" v-bind="journal({kind:k})">
            <span class="inline"><Icon :name="k" :class="k==='expense'?'negative':'positive'"/>{{name}}</span>
            <Money :asset="currency" :n="total[k]"/>
          </a>
          <ExcludedAmount :asset="currency" :n="excluded?.[k]" v-bind="destination('report',{...selectionFilters,exceptions:'only'})"/>
        </div>
        <div class="panel">
          <span class="inline"><Icon name="graph" class="accent"/>Разница</span>
          <Money :class="total.income<total.expense?'negative':'positive'" :asset="currency" :n="total.income-total.expense" signed/>
          <small v-if="excluded">С учётом всех <Money v-if="fullDifference!==null" :asset="currency" :n="fullDifference" signed/>
            <span v-else class="incomplete">· нет курса</span>
          </small>
        </div>
      </div>
      <section class="panel chart" v-if="current">
        <div class="between">
          <h2>{{stepTitle}}</h2>
          <div class="legend flex wrap"><span class="out">Расходы</span><span class="in">Доходы</span></div>
        </div>
        <div class="plot" v-if="!hidden">
          <button v-for="(bar,i) in breakdown.bars" :key="bar.k" :aria-label="caption(bar.k)"
            :class="{chosen:current.k===bar.k}" @pointerenter="selected=bar.k" @focus="selected=bar.k"
            @click="selected=bar.k">
            <span class="bars"><i class="out" :style="{height:bar.h1+'%'}"></i><i class="in" :style="{height:bar.h2+'%'}"></i></span>
            <small v-if="i%Math.ceil(breakdown.bars.length/8)===0">{{caption(bar.k,true)}}</small>
          </button>
        </div>
        <div class="flex wrap readout">
          <strong>{{caption(current.k)}}</strong>
          <a class="link out" v-bind="journal({from:current.from,to:current.to,kind:'expense'})"><Money :asset="currency" :n="current.expense"/></a>
          <a class="link in" v-bind="journal({from:current.from,to:current.to,kind:'income'})"><Money :asset="currency" :n="current.income"/></a>
          <a class="link" v-bind="journal({from:current.from,to:current.to})">За период<Icon name="next" :size="14"/></a>
        </div>
      </section>
      <section class="panel ranking" :style="{'--levels':breakdown.levels}">
        <div class="between">
          <div class="segment flex"><button v-for="(title,k) of {expense:'Расходы',income:'Доходы'}" :key="k" :aria-pressed="mode===k" @click="mode=k">{{title}}</button></div>
          <div class="segment flex"><button :aria-pressed="!byAccount" @click="byAccount=false">По статьям</button><button :aria-pressed="byAccount" @click="byAccount=true">По счетам</button></div>
        </div>
        <div class="empty" v-if="!breakdown.parts.length">Нет данных для такой разбивки</div>
        <div class="rank-line" v-for="row of breakdown.parts.slice(0,limit)" :key="row.id+'-'+row.direct" :style="{'--depth':row.guides.length}">
          <span v-if="row.guides.length" class="twigs" aria-hidden="true"><i v-for="(trunk,k) of row.guides" :key="k" :class="{trunk}"></i></span>
          <button v-if="row.folder" class="iconbtn" :aria-label="'Подстатьи · '+label(row.id)" :aria-expanded="expanded.has(row.id)" @click="toggle(row.id);limit=Infinity">
            <Icon :name="expanded.has(row.id)?'down':'next'" :size="16"/>
          </button>
          <a class="rank-row" :title="path(row.id)" v-bind="openItem(row.id,row.direct)">
            <span>{{label(row.id)}}<small v-if="row.direct"> · напрямую</small></span>
            <span class="barbase"><i v-if="!hidden" :class="'tone'+row.tone" :style="{width:row.w+'%'}"></i></span>
            <small>{{hidden?'—':ratio(row.n*100n,total[mode],1)+'%'}}</small>
            <Money :asset="currency" :n="row.n"/>
            <Icon name="next" :size="14"/>
          </a>
        </div>
        <button class="more-link" v-if="breakdown.parts.length>limit" @click="limit=breakdown.parts.length">Показать все · {{breakdown.parts.length}}</button>
      </section>
      <div class="muted micro legend-foot">
        <p v-if="total.transfer||total.exchange" class="net-change">
          Изменение по выборке с учётом обменов и переводов
          <Money :asset="currency" :n="total.income-total.expense+total.transfer+total.exchange" signed/>
        </p>
        В разнице учтены только доходы и расходы, включая комиссии.
        <a class="link" v-bind="journal({kind:'transfer'})">Переводы</a> и
        <a class="link" v-bind="journal({kind:'exchange'})">обмены</a> можно посмотреть отдельно.
      </div>
    </template>
  </section>
</template>
