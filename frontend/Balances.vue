<script setup lang="ts">
import {destination,initial,preference,relativeDay,useDay,useView} from './navigation'
import {computed,reactive,ref} from 'vue'
import {archivedBy,asof,day,viewToday as today,formatDay,iso,monthStart,listSearch,icon,path,prefs,state,toggleFold,units,
  accounts,mainAsset,preferred,unitOptions,displayAsset,type Go,type Item,type MoneyRow} from './model'
import {useData} from './useData'
import {discrepancy,linked} from './debts'
import {favoriteOrder,treeLevels} from './tree'
import {convert,sums} from './money'
import Money from './Money.vue'
import Openings from './Openings.vue'
import Picker from './Picker.vue'
import DateNav from './DateNav.vue'
import Icon from './Icon.vue'
import Notice from './Notice.vue'
import TableExport from './TableExport.vue'
const props=defineProps<{go:Go;wide?:boolean;hidden?:boolean}>()
const seed=initial.value
const options=reactive({
  debts:preference('debts',seed.debts),archive:preference('archive',seed.archive),zeros:preference('zeros',seed.zeros),
  balanceConvert:preference('balanceConvert',seed.balanceTarget===undefined?undefined:!!seed.balanceTarget),
  balanceUnit:preference('balanceUnit',seed.balanceTarget||undefined)
})
asof.value=relativeDay(seed.asof)
const balanceDay=useDay(asof,seed.asof)
const include=preference('includeExcluded',seed.excluded)
function fold(id:string){
  if(id==='excluded')include.value=!include.value
  else toggleFold(prefs.folded,id)
}
// Keep the sidebar's date and filters in the URL even while the panel is hidden.
const {data,error,loading}=useData('balances',()=>props.hidden?null:{day:asof.value})
const account=ref(seed.balanceAccount)
const opening=ref<string>()
const search=ref(seed.search||'')
const q=computed(()=>listSearch(search.value))
const balanceUnit=computed(()=>displayAsset(options.balanceUnit))
const target=computed(()=>options.balanceConvert?units.value[balanceUnit.value]:undefined)
useView(()=>({balanceAccount:account.value,asof:balanceDay.value,search:search.value,
  debts:options.debts,archive:options.archive,zeros:options.zeros,excluded:include.value,balanceTarget:target.value?.id||''}),true)
const sum=(rows:MoneyRow[])=>{
  const totals=sums(rows)
  return state.value!.assets.filter(c=>Object.hasOwn(totals,c.id)).map(c=>({asset:c.id,minor:String(totals[c.id])}))
}
type Node={key:string;label:string;children?:Node[];icon?:string;account?:Item;balances:MoneyRow[];folded?:boolean;incomplete?:boolean}
const view=computed(()=>{
  const tree:(Node & {guides:boolean[]})[]=[],included:MoneyRow[]=[]
  function append(node:Node,guides:boolean[]=[]){
    tree.push({...node,guides})
    node.children?.forEach((child,i,siblings)=>append(child,[...guides,i<siblings.length-1]))
  }
  const objects=state.value!.objects.filter(o=>['account','folder'].includes(o.kind) && (options.archive||!archivedBy.value.has(o.id)))
  if(prefs.favoriteAccounts.length)objects.sort(favoriteOrder(prefs.favoriteAccounts,new Set(objects.map(o=>o.id))))
  const children=Map.groupBy(objects,o=>o.parent)
  const rank=new Map(state.value!.assets.map((c,i)=>[c.id,i]))
  const rows=Map.groupBy((data.value?.balances||[]).slice().sort((a,b)=>rank.get(a.asset)!-rank.get(b.asset)!),r=>r.account)
  const to=target.value, quotes=data.value?.quotes||{}
  const missing=new Set<string>(),ids=new Set<string>()
  const accounts=new Map<string,MoneyRow[]|null>()
  const showZero=options.zeros||!!q.value||!!account.value
  for(const o of objects){
    if(o.kind!=='account'||account.value&&o.id!==account.value||(o.debt&&!options.debts)||q.value&&!q.value.matches(path(o.id)))continue
    const list=(rows.get(o.id)||[]).filter(r=>BigInt(r.minor)!==0n||options.zeros&&(options.archive||!units.value[r.asset]?.hidden))
    if(!list.length&&!showZero&&!discrepancy(o.id))continue
    const section=o.excluded?'excluded':'money'
    if(!to){
      if(!o.debt)accounts.set(section+':'+o.id,list)
      else {
        const owed=list.filter(r=>BigInt(r.minor)>0n), debt=list.filter(r=>BigInt(r.minor)<0n)
        if(owed.length)accounts.set('owed:'+o.id,owed)
        if(debt.length)accounts.set('debt:'+o.id,debt)
        if(!owed.length&&!debt.length)accounts.set('zero:'+o.id,list)
      }
      continue
    }
    // Сначала сводим валюты одного счёта. Только полное сальдо определяет сторону долга.
    const counted=!o.excluded||include.value
    let net=0n, complete=true
    for(const row of list){
      const from=units.value[row.asset]
      const n=convert(BigInt(row.minor),from,to,quotes)
      if(n===null){
        complete=false
        if(counted)for(const c of [from,to])if(!quotes[c.id]?.n)missing.add(c.id)
      }else net+=n
    }
    if(complete&&!net&&!showZero&&!discrepancy(o.id))continue
    const side=!o.debt?section:!complete?'unknown':net<0n?'debt':net>0n?'owed':'zero'
    accounts.set(side+':'+o.id,complete?[{asset:to.id,minor:String(net)}]:null)
  }
  for(const [section,title] of [['money',''],['excluded','Скрытые суммы'],['owed','Мне должны'],['debt','Я должен'],['zero','Долги с нулевым остатком'],['unknown','Долги без курса']]){
    const excluded=section==='excluded'
    const folded=excluded?!include.value:!account.value&&!q.value&&prefs.folded.includes(section)
    const counted=!excluded||!folded
    function branch(parent:string|null){
      const nodes:Node[]=[],values:MoneyRow[]=[]
      let incomplete=false
      for(const o of children.get(parent)||[]){
        const key=section+':'+o.id
        if(o.kind==='folder'){
          const below=branch(o.id)
          if(!below.nodes.length)continue
          const folded=!account.value&&!q.value&&prefs.folded.includes(key)
          nodes.push({key,label:o.name,icon:o.icon,folded,children:folded?undefined:below.nodes,
            balances:folded?sum(below.values):[],incomplete:folded&&below.incomplete})
          values.push(...below.values)
          if(below.incomplete)incomplete=true
          continue
        }
        const balances=accounts.get(key)
        if(balances===undefined)continue
        // Ordinary folded folders still count. One debt can appear on both sides.
        if(counted)ids.add(o.id)
        nodes.push({key,label:o.name,account:o,balances:balances||[],incomplete:!balances})
        if(balances)values.push(...balances)
        else incomplete=true
      }
      return {nodes,values,incomplete}
    }
    const block=branch(null)
    if(!block.nodes.length)continue
    if(title)append({key:section,label:title,folded,children:folded?undefined:block.nodes,
      balances:folded&&!excluded?sum(block.values):[],incomplete:folded&&!excluded&&block.incomplete})
    else if(!folded)for(const node of block.nodes)append(node)
    if(counted)included.push(...block.values)
  }
  return {tree,levels:treeLevels(tree),total:sum(included),accounts:[...ids],missing:[...missing].map(id=>units.value[id].name).join(', '),
    asset:missing.size===1?[...missing][0]:undefined}
})
function open(id:string){return destination('statement',{account:id,from:monthStart(asof.value),to:asof.value})}
</script>
<template>
  <aside v-if="!hidden" id="balances" class="panel balances" :aria-busy="loading">
    <div class="balance-top">
      <div class="between balance-head">
        <h2>Остатки</h2>
        <DateNav small v-model="asof"/>
        <div class="flex">
          <TableExport view="balances" :data="data" :loading="loading" :error="error"
            :query="{from:asof,to:asof,accounts:view.accounts,zeros:options.zeros,archive:options.archive,target:target?.id}">
            <strong>На {{iso(asof)}} · счетов в выборке — {{view.accounts.length}}</strong>
            <p>{{options.debts?'С долгами':'Без долгов'}} · {{options.archive?'с архивом':'без архива'}} · {{options.zeros||q?'с нулевыми остатками':'без нулевых остатков'}}</p>
            <p v-if="q">Поиск по счетам · «{{search.trim()}}»</p>
            <p v-if="view.tree.some(o=>o.key==='excluded'&&o.folded)">Счета из свёрнутого раздела «Скрытые суммы» не войдут в файл.</p>
            <p>{{target?'Пересчёт в '+target.name+' на выбранную дату':'В исходных валютах'}}</p>
            <p v-if="view.missing" class="incomplete">Нет курса · {{view.missing}}. Счета без полной оценки не входят в итог.</p>
          </TableExport>
          <button class="iconbtn" aria-label="Настроить остатки" :aria-expanded="prefs.balanceFilters"
            :title="target?'Пересчёт в '+target.code:'Настроить остатки'" :class="{chosen:prefs.balanceFilters,active:!!target}"
            @click="prefs.balanceFilters=!prefs.balanceFilters"><Icon name="filter"/></button>
          <button class="iconbtn full-toggle" :aria-label="wide?'Вернуться к вводу':'Развернуть остатки'" @click="go(wide?'home':'balances')"><Icon :name="wide?'shrink':'expand'" :size="16"/></button>
        </div>
      </div>
      <div v-if="prefs.balanceFilters" class="balance-options stack">
        <div class="searchbox"><Icon name="search"/><input v-model="search" type="search" aria-label="Найти счёт" placeholder="Найти счёт"></div>
        <label class="inline"><input type="checkbox" v-model="options.debts">С долгами</label>
        <label class="inline"><input type="checkbox" v-model="options.archive">С архивными счетами и валютами</label>
        <label class="inline"><input type="checkbox" v-model="options.zeros">Показывать нулевые</label>
        <div class="valuation between wrap">
          <label class="inline"><input type="checkbox" v-model="options.balanceConvert">Пересчитать в валюту</label>
          <Picker :model-value="balanceUnit" @pick="options.balanceUnit=$event" :options="unitOptions" label="Валюта остатков" :disabled="!options.balanceConvert" small/>
        </div>
      </div>
      <div class="flex wrap" v-if="asof!==today || day!==asof">
        <button class="link" v-if="asof!==today" @click="asof=today">На сегодня</button>
        <button class="link" v-if="day!==asof" @click="asof=day">На {{formatDay(day)}}</button>
      </div>
      <button class="chip" v-if="account" @click="account=undefined">{{path(account)}}<Icon name="close"/></button>
      <button class="chip" v-if="!prefs.balanceFilters&&q" @click="search=''">{{search}}<Icon name="close"/></button>
      <button v-if="view.missing" class="link incomplete" @click="go('catalog',{tab:'asset',from:asof,asset:view.asset})">Нет курса · {{view.missing}}</button>
    </div>
    <div class="balance-body" :style="{'--levels':view.levels}">
      <Notice :error="error"/>
      <p v-if="!view.tree.length && !error" class="empty">{{loading?'Загрузка…':'Нет счетов по этому фильтру'}}</p>
      <div v-for="o of view.tree" :key="o.key" class="branch" :style="{'--level':o.guides.length}">
        <span v-if="o.guides.length" class="twigs" aria-hidden="true"><i v-for="(trunk,k) in o.guides" :key="k" :class="{trunk}"></i></span>
        <component :is="o.account?'a':'button'" :class="o.account?'balance-row':['group-row',{root:!o.guides.length}]" :aria-expanded="o.account?undefined:!o.folded"
          :title="o.account?'Открыть выписку · '+path(o.account.id):undefined"
          :disabled="!!(q||account)&&!o.account&&o.key!=='excluded'"
          v-bind="o.account?open(o.account.id):{onClick:()=>fold(o.key)}">
          <span v-if="o.account" class="account-label">
            <img v-if="icon(o.account.icon)" :src="icon(o.account.icon)" alt=""><Icon v-else name="wallet" :size="16"/>
            <span>{{o.label}} <small v-if="archivedBy.has(o.account.id)">архив</small></span>
          </span>
          <span v-else class="folder-label">
            <Icon :name="o.folded?'next':'down'" :size="14"/>
            <img v-if="icon(o.icon)" :src="icon(o.icon)" alt="">
            <Icon v-else :name="o.key==='debt'?'expense':o.key==='owed'?'income':o.key==='excluded'?'mask':'folder'" :size="17"/>
            <span>{{o.label}}</span>
          </span>
          <span v-if="o.balances.length||o.account||o.incomplete" class="balances-nums">
            <Money v-for="v of o.balances" :key="v.asset" :class="{negative:BigInt(v.minor)<0n,positive:BigInt(v.minor)>0n}" :n="v.minor" :asset="v.asset"/>
            <small v-if="o.incomplete" class="incomplete">{{o.balances.length?'Частично':'Нет курса'}}</small>
            <Money v-else-if="o.account&&!o.balances.length&&options.zeros&&data&&!error" n="0" :asset="preferred(o.account.id)||mainAsset"/>
            <small v-else-if="!o.balances.length">{{o.account&&discrepancy(o.account.id)?'0':'—'}}</small>
          </span>
        </component>
        <button v-if="o.account&&discrepancy(o.account.id)" class="debt-flag" :class="{stale:linked[o.account.id].stale}"
          :aria-label="(linked[o.account.id].asOf?'Остатки расходились при сверке':'Остатки расходятся сейчас')+' · '+o.label"
          :title="linked[o.account.id].stale||linked[o.account.id].asOf?'Остатки расходились при последнем обновлении':'Остатки расходятся сейчас'"
          @click="go('settlements',{account:o.account.id})">≠</button>
      </div>
      <Picker v-if="data?.emptyJournal&&!error" create="account" action="link" glyph="wallet"
        label="Указать начальные остатки" empty="Указать начальные остатки" :options="accounts" model-value="" @update:model-value="opening=$event"/>
      <div v-if="target&&(view.total.length||view.missing)" class="grand converted">
        <div class="between">
          <strong>{{view.missing&&view.total.length?'По счетам с курсом':'Итого'}}</strong>
          <Money v-if="view.total.length" :n="view.total[0].minor" :asset="target.id" :class="{negative:BigInt(view.total[0].minor)<0n}"/>
          <span v-else class="incomplete">Нет курса</span>
        </div>
        <small v-if="q" class="mint">Только найденные счета</small>
        <small>{{options.debts?'С долгами':'Без долгов'}} · {{options.archive?'с архивом':'без архива'}}</small>
      </div>
      <details v-else-if="view.total.length" :open="prefs.totalOpen" @toggle="prefs.totalOpen=($event.target as HTMLDetailsElement).open" class="grand">
        <summary>Итого по валютам</summary>
        <small v-if="q" class="mint">Только найденные счета</small>
        <div v-for="v of view.total" :key="v.asset" class="between">
          <span class="muted">{{units[v.asset].code}}<small v-if="units[v.asset].hidden"> · {{units[v.asset].name}}</small></span>
          <Money :n="v.minor" :asset="v.asset" :class="{negative:BigInt(v.minor)<0n}"/>
        </div>
        <small>{{options.debts?'С долгами':'Без долгов'}} · {{options.archive?'с архивом':'без архива'}}</small>
      </details>
    </div>
  </aside>
  <Openings v-if="opening" :account="opening" @close="opening=''" @saved="opening=''"/>
</template>
