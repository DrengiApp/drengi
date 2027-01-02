<script setup lang="ts">
import {computed,nextTick,ref,useId,watch} from 'vue'
import {initial,preference,useView,navigate,card,closeCard,details,destination,rowLinks} from './navigation'
import {defaultAccount} from './tree'
import {accounts,cutSummary,displayAsset,iso,items,path,searchLimit,singular,unitOptions,units,viewZone as zone,type Filters,type Go,type Line} from './model'
import {useData} from './useData'
import {initialPeriod} from './periods'
import {useFilters} from './useFilters'
import TableExport from './TableExport.vue'
import RateMode from './RateMode.vue'
import Picker from './Picker.vue'
import Account from './Account.vue'
import Openings from './Openings.vue'
import AccountName from './AccountName.vue'
import Money from './Money.vue'
import Icon from './Icon.vue'
import Pager from './Pager.vue'
import Period from './Period.vue'
import Notice from './Notice.vue'
import LineNotes from './LineNotes.vue'
import DebtStrip from './DebtStrip.vue'

const p=defineProps<{initial?:Partial<Filters>;go:Go}>()
const emit=defineEmits<{receipt:[id:string]}>()
const prefix=useId()
const f=ref<Filters>(initialPeriod({account:defaultAccount.value,...p.initial}))
const offset=ref(initial.value.offset||0),top=ref<HTMLElement>()
const account=computed(()=>items.value[f.value.account!])
watch(account,(next,old)=>{if(old&&!next){if(card.value.item||card.value.openings)closeCard();f.value.account=defaultAccount.value}})
const filters=useFilters(f)
const unit=preference('statementUnit',p.initial?.target)
const current=preference('statementCurrent',p.initial?.mode?p.initial.mode==='current':undefined)
const target=computed(()=>unit.value?displayAsset(unit.value):'')
const selection=computed(()=>({...f.value,target:target.value,mode:current.value?'current' as const:'historical' as const}))
useView(()=>({filters:selection.value,offset:offset.value}))
function choose(id?:string){
  if(!id||f.value.account===id)return
  const next={...selection.value,account:id}
  if(next.preset==='after')Object.assign(next,initialPeriod({account:id,preset:items.value[id]?.through?'after':'month'}))
  navigate('statement',next)
}
const query=computed<Filters|null>(()=>account.value&&filters.value.value?{...filters.value.value,target:target.value,mode:current.value?'current':'historical'}:null)
const columns=['initial','incoming','outgoing','closing'] as const
const titles={initial:'На начало',incoming:'Приход',outgoing:'Расход',closing:'На конец'}
const turnover={initial:'',incoming:'positive',outgoing:'negative',closing:''}
watch([f,zone],()=>offset.value=0,{deep:true})
const {data,error,loading}=useData('statement',()=>query.value?{...query.value,offset:offset.value}:null,65)
defineExpose({linesFor(op:string){
  const page=data.value
  if(!page?.otherLines||loading.value)return
  // Omitted means complete on this page. null means the whole group must wait.
  const extra=Object.hasOwn(page.otherLines,op)?page.otherLines[op]:[]
  if(extra===null)return
  const lines=page.rows.filter(r=>r.op===op)
  if(lines.length)return lines.concat(extra).sort((a,b)=>Number(BigInt(a.id)-BigInt(b.id)))
}})
const valuation=computed(()=>data.value?.valuation)
function flip(n:number){offset.value=n;nextTick(()=>top.value?.scrollIntoView())}
const title=(r:Line)=>path(r.ref)||singular[r.kind]
const arrow=(r:Line)=>BigInt(r.minor)<0n?'→':'←'
</script>
<template>
  <section class="panel statement" ref="top" :aria-busy="loading">
    <div class="between section-title">
      <div class="inline">
        <h2>Выписка</h2>
        <Picker :model-value="target" @pick="unit=$event" :options="unitOptions" empty="Без пересчёта" label="Валюта итога выписки" small/>
        <RateMode v-if="target" v-model="current"/>
      </div>
      <div class="flex wrap">
        <a v-if="query" class="link" v-bind="destination('journal',selection)">В журнал<Icon name="next" :size="15"/></a>
        <a v-if="account" class="link muted" aria-haspopup="dialog" v-bind="details({openings:true})"><Icon name="wallet" :size="16"/>Начальные остатки</a>
        <a v-if="account" class="link muted" aria-haspopup="dialog" v-bind="details({item:account.id})"><Icon name="settings" :size="16"/>Сверка и настройки</a>
        <TableExport view="statement" :query="query" :data="data" :loading="loading" :error="filters.error||error"/>
      </div>
    </div>
    <div class="pick-row">
      <Picker :model-value="f.account!" @update:model-value="choose" label="Счёт выписки" :options="accounts" glyph="wallet"/>
      <Picker :model-value="f.asset||''" @update:model-value="f.asset=$event" label="Валюта выписки" :options="unitOptions" empty="Все валюты"/>
    </div>
    <div v-if="account?.through" class="micro inline mint wrap">
      <span class="inline"><Icon name="lock" :size="14"/>Сверено по {{cutSummary(account.through,zone)}} включительно</span>
    </div>
    <DebtStrip v-if="account?.debt" :filters="f" sync/>
    <Period v-model="f"/>
    <div class="searchbox statement-search">
      <Icon name="search" :size="16"/><input type="search" aria-label="Поиск в выписке" placeholder="Статья, встречный счёт, комментарий, ссылка" v-model="f.text" :maxlength="searchLimit">
    </div>
    <p class="micro muted" v-if="f.text">Поиск скрывает строки. Остатки и обороты учитывают все движения за период.</p>
    <Notice :error="filters.error||error"/>
    <template v-if="data">
      <div class="table-wrap" v-if="data.totals.length">
        <table class="summary-table">
          <thead><tr><th scope="col">Валюта</th><th v-for="k in columns" :key="k" scope="col">{{titles[k]}}</th></tr></thead>
          <tbody><tr v-for="t of data.totals" :key="t.asset">
            <td><button class="link" @click="f.asset=t.asset" title="Выбрать валюту">{{units[t.asset].code}}</button></td>
            <td v-for="k in columns" :key="k" :data-title="titles[k]">
              <Money :n="t[k]" :asset="t.asset" :class="t[k]!=='0'&&turnover[k]"/>
            </td>
          </tr></tbody>
          <tfoot v-if="valuation">
            <tr><th scope="row">Итого · {{units[valuation.asset].code}}</th>
              <td v-for="k in columns" :key="k" :data-title="titles[k]">
                <Money v-if="valuation[k]!=null" :asset="valuation.asset" :n="valuation[k]!" :class="valuation[k]!=='0'&&turnover[k]"/>
                <span class="incomplete" v-else>Нет курса</span>
              </td>
            </tr>
          </tfoot>
        </table>
      </div>
      <p class="micro muted" v-if="valuation?.difference && valuation.difference!=='0'">
        {{valuation.mode==='current'?'Округление':'Переоценка и округление'}}
        <Money :asset="valuation.asset" :n="valuation.difference" signed/>
      </p>
      <div v-if="data.total" class="between">
        <button class="link muted" @click="f.asc=!f.asc"><Icon name="history" :size="16"/>{{f.asc?'Сначала старые':'Сначала новые'}}</button>
      </div>
      <div v-if="data.total" class="stmt-row headings"><span>Дата и время</span><span>Операция</span><span>Движение</span><span>Остаток</span></div>
      <div class="stmt-row" v-for="r of data.rows" :key="r.id" :id="prefix+'-'+r.id" v-bind="rowLinks">
        <time>{{iso(r.when)}} <small>{{r.when.slice(11,16)}}</small></time>
        <span class="row-info">
          <a v-bind="details({op:r.op})" @click.stop class="op-title" :aria-labelledby="prefix+'-'+r.id">{{title(r)}}<AccountName v-if="r.peer" :account="r.peer" :arrow="arrow(r)"/>
            <small v-if="r.relatedCount" class="inline linked-count" :aria-label="'Ссылок и связей — '+r.relatedCount"><Icon name="link" :size="14"/>{{r.relatedCount}}</small>
          </a>
          <LineNotes :rows="[r]"/>
        </span>
        <span class="statement-amount">
          <template v-if="valuation && r.asset!==valuation.asset">
            <Money v-if="r.converted!=null" :asset="valuation.asset" :n="r.converted" flow/>
            <small v-else class="incomplete">Нет курса</small>
            <small><Money :asset="r.asset" :n="r.minor" flow/></small>
          </template>
          <Money v-else :asset="r.asset" :n="r.minor" flow/>
        </span>
        <Money class="remaining" :asset="r.asset" :n="r.running!"/>
      </div>
      <Pager :total="data.total" :model-value="offset" @update:model-value="flip"/>
    </template>
    <Notice v-if="!filters.error&&!error" error="" :loading="loading" :empty="!data?.total"/>
    <Account v-if="card.item&&account" :account="account.id" :date="f.to" @close="closeCard()" @receipt="emit('receipt',$event)"
      @settlements="go('settlements',{account:$event,from:f.from,to:f.to})"/>
    <Openings v-if="card.openings&&account" :account="account.id" @close="closeCard()" @saved="closeCard()"/>
  </section>
</template>
