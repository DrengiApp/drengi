<script setup lang="ts">
import {computed,nextTick,ref,useId,watch} from 'vue'
import {accounts,afterCut,cutSummary,defaultAccount,displayAsset,prefs,iso,items,path,period,singular,unitOptions,units,zone,type Filters,type Go,type Line} from './model'
import {useData} from './useData'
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
const emit=defineEmits<{open:[id:string];receipt:[id:string]}>()
const prefix=useId()
const f=ref<Filters>({...period(),account:defaultAccount(),...p.initial})
const offset=ref(0),settings=ref(false),top=ref<HTMLElement>()
const openings=ref(false)
const account=computed(()=>items.value[f.value.account!])
watch(account,(next,old)=>{if(old&&!next){settings.value=false;openings.value=false;f.value.account=defaultAccount()}})
const filters=useFilters(f)
const target=computed(()=>prefs.statementUnit?displayAsset(prefs.statementUnit):'')
const query=computed<Filters|null>(()=>account.value&&filters.value.value?{...filters.value.value,target:target.value,mode:prefs.statementCurrent?'current':'historical'}:null)
const columns=['initial','incoming','outgoing','closing'] as const
const titles={initial:'На начало',incoming:'Приход',outgoing:'Расход',closing:'На конец'}
const nextDay=computed(()=>account.value?.through ? afterCut(account.value.through).slice(0,10) : '')
function afterCutoff(){
  f.value={...f.value,from:nextDay.value,after:account.value.through!,text:''}
}
watch([f,zone],()=>offset.value=0,{deep:true})
const {data,error,loading}=useData('statement',()=>query.value?{...query.value,offset:offset.value}:null,65)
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
        <Picker :model-value="target" @pick="prefs.statementUnit=$event" :options="unitOptions" empty="Без пересчёта" label="Валюта итога выписки" small/>
        <RateMode v-if="target" v-model="prefs.statementCurrent"/>
      </div>
      <div class="flex wrap">
        <button class="link muted" :disabled="!account" aria-haspopup="dialog" @click="openings=true"><Icon name="wallet" :size="16"/>Начальные остатки</button>
        <button class="link muted" :disabled="!account" @click="settings=true"><Icon name="settings" :size="16"/>Сверка и настройки</button>
        <TableExport view="statement" :query="query" :data="data" :loading="loading" :error="filters.error||error"/>
      </div>
    </div>
    <div class="pick-row">
      <Picker :model-value="f.account!" @update:model-value="f.account=$event" label="Счёт выписки" :options="accounts" glyph="wallet"/>
      <Picker :model-value="f.asset||''" @update:model-value="f.asset=$event" label="Валюта выписки" :options="unitOptions" empty="Все валюты"/>
    </div>
    <div v-if="account?.through" class="micro inline mint wrap">
      <span class="inline"><Icon name="lock" :size="14"/>Сверено по {{cutSummary(account.through)}} включительно</span>
      <button class="link" v-if="!f.after&&nextDay<=f.to" @click="afterCutoff">После сверки<Icon name="next" :size="13"/></button>
    </div>
    <DebtStrip v-if="account?.debt" :filters="f" :go="go" sync/>
    <Period v-model="f"/>
    <div class="searchbox statement-search">
      <Icon name="search" :size="16"/><input type="search" aria-label="Поиск в выписке" placeholder="Статья, встречный счёт, комментарий" v-model="f.text" maxlength="160">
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
              <Money :n="t[k]" :asset="t.asset" :class="{positive:k==='incoming',negative:k==='outgoing'}"/>
            </td>
          </tr></tbody>
          <tfoot v-if="valuation">
            <tr><th scope="row">Итого · {{units[valuation.asset].code}}</th>
              <td v-for="k in columns" :key="k" :data-title="titles[k]">
                <Money v-if="valuation[k]!=null" :asset="valuation.asset" :n="valuation[k]!" />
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
        <button class="link" @click="go('journal',{...f,target,mode:prefs.statementCurrent?'current':'historical'})">В журнал<Icon name="next" :size="15"/></button>
      </div>
      <div v-if="data.total" class="stmt-row headings"><span>Дата и время</span><span>Операция</span><span>Движение</span><span>Остаток</span></div>
      <div class="stmt-row" v-for="r of data.rows" :key="r.id" :id="prefix+'-'+r.id" @click="emit('open',r.op)">
        <time>{{iso(r.when)}} <small>{{r.when.slice(11,16)}}</small></time>
        <span class="row-info">
          <button type="button" class="op-title" :aria-labelledby="prefix+'-'+r.id">{{title(r)}}<AccountName v-if="r.peer" :account="r.peer" :arrow="arrow(r)"/>
            <small v-if="r.relatedCount" class="inline linked-count" :aria-label="'Связанных операций — '+r.relatedCount"><Icon name="link" :size="14"/>{{r.relatedCount}}</small>
          </button>
          <LineNotes :rows="[r]"/>
        </span>
        <span class="statement-amount">
          <template v-if="valuation && r.asset!==valuation.asset">
            <Money v-if="r.converted!=null" :asset="valuation.asset" :n="r.converted" :class="BigInt(r.minor)>0n?'positive':'negative'" signed/>
            <small v-else class="incomplete">Нет курса</small>
            <small><Money :asset="r.asset" :n="r.minor" signed/></small>
          </template>
          <Money v-else :asset="r.asset" :n="r.minor" :class="BigInt(r.minor)>0n?'positive':'negative'" signed/>
        </span>
        <Money class="remaining" :asset="r.asset" :n="r.running!"/>
      </div>
      <Pager :total="data.total" :model-value="offset" @update:model-value="flip"/>
    </template>
    <Notice v-if="!filters.error&&!error" error="" :loading="loading" :empty="!data?.total"/>
    <Account v-if="settings" :account="f.account!" :date="f.to" @close="settings=false" @receipt="emit('receipt',$event)"
      @settlements="go('settlements',{account:$event,from:f.from,to:f.to})"/>
    <Openings v-if="openings" :account="f.account!" @close="openings=false" @saved="openings=false"/>
  </section>
</template>
