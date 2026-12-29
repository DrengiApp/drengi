<script setup lang="ts">
import {computed} from 'vue'
import version from '../VERSION?raw'
import {local,type InstallationStats} from './model'
import Icon from './Icon.vue'

const props=defineProps<{stats:InstallationStats;busy:boolean}>()
const emit=defineEmits<{refresh:[];users:[]}>()
const host=location.host
const totals={users:['Пользователи','people'],books:['Бюджеты','wallet'],accounts:['Счета','bank'],operations:['Операции','sheet']}
const activity={newUsers:'Новые пользователи',newBooks:'Новые бюджеты',activeBooks:'Бюджеты с новыми операциями',
  startedBooks:'Из них с первой операцией',imports:'Успешные импорты'}
const modes={invite:'Только по приглашениям',telegram:'Свободная через Telegram',open:'Свободная любым доступным способом'}
const access={sessions:'Действующие сеансы',services:'Сервисные аккаунты',keys:'API-ключи',invites:'Активные приглашения'}
const storage=computed(()=>{
  const {journal,history,archives,rates,receipts,bytes}=props.stats
  return [
    {label:'Журнал',size:journal,color:'var(--mint-text)'},
    {label:'История правок',size:history,color:'var(--sky)'},
    {label:'Чеки и оригиналы',size:receipts,color:'var(--red)'},
    {label:'Архивы и импорт',size:archives,color:'var(--lilac)'},
    {label:'Курсы',size:rates,color:'var(--gold)'},
    {label:'Прочее',size:Math.max(0,bytes-journal-history-archives-rates-receipts),color:'var(--dim)'}
  ]
})
function size(bytes:number){
  const units=['Б','КБ','МБ','ГБ','ТБ']
  let unit=0
  while(bytes>=1000 && unit<units.length-1){bytes/=1000;unit++}
  return bytes.toLocaleString('ru',{maximumFractionDigits:1})+' '+units[unit]
}
</script>
<template>
  <div class="summary stack">
    <div class="between wrap">
      <strong class="inline"><Icon name="server"/>{{local?'Локально · ':''}}{{host}}</strong>
      <small>Дреньги {{version.trim()}}</small>
    </div>
    <dl class="totals">
      <div v-for="([label,icon],key) in totals" :key="key">
        <dt><Icon :name="icon" :size="16"/>{{label}}</dt>
        <dd>{{stats[key].toLocaleString('ru')}}</dd>
      </div>
    </dl>
    <section class="activity">
      <div class="between wrap">
        <h3>Активность</h3>
        <button class="link" :disabled="busy" @click="emit('refresh')">
          <Icon name="refresh" :size="16"/>{{busy?'Обновляю…':'Обновить'}}
        </button>
      </div>
      <table aria-label="Активность на установке">
        <thead>
          <tr><th scope="col">За последние</th><th scope="col">24 часа</th><th scope="col">7 дней</th></tr>
        </thead>
        <tbody>
          <tr v-for="(label,key) in activity" :key="key">
            <th scope="row">{{label}}</th>
            <td>{{stats[`${key}Day`].toLocaleString('ru')}}</td>
            <td>{{stats[`${key}Week`].toLocaleString('ru')}}</td>
          </tr>
        </tbody>
      </table>
      <small>Статистика с {{new Date(stats.trackedSince*1000).toLocaleString('ru',{dateStyle:'short',timeStyle:'short'})}}.
        Учитывается время добавления операций, включая импорт истории. Начальные остатки не считаются.</small>
      <div class="between wrap">
        <span class="micro">Регистрация · {{modes[stats.registration]}}</span>
        <button class="link" :disabled="busy" @click="emit('users')">Пользователи<Icon name="next" :size="16"/></button>
      </div>
    </section>
    <section>
      <div class="between wrap">
        <h3>Размер базы</h3>
        <strong>{{size(stats.bytes)}}</strong>
      </div>
      <div class="distribution" aria-hidden="true">
        <span v-for="part in storage" :key="part.label" :style="{flexGrow:part.size,background:part.color}"></span>
      </div>
      <dl class="sizes">
        <div v-for="part in storage" :key="part.label" class="between">
          <dt><i :style="{background:part.color}"></i>{{part.label}}</dt>
          <dd>{{size(part.size)}}</dd>
        </div>
      </dl>
      <div class="between wrap micro">
        <span>Временные выгрузки вне базы</span>
        <strong>{{size(stats.exports)}}</strong>
      </div>
    </section>
    <section>
      <h3>Защита и доступ</h3>
      <dl class="access">
        <div class="between">
          <dt>Пользователи с 2FA</dt>
          <dd>{{stats.protectedUsers.toLocaleString('ru')}} из {{stats.users.toLocaleString('ru')}}</dd>
        </div>
        <div v-for="(label,key) in access" :key="key" class="between">
          <dt>{{label}}</dt>
          <dd>{{stats[key].toLocaleString('ru')}}</dd>
        </div>
      </dl>
    </section>
  </div>
</template>

<style scoped>
.summary {container-type:inline-size;overflow-wrap:anywhere;gap:18px}
.summary strong .icon {color:var(--mint-text)}
dl,dd {margin:0}
dt {display:flex;align-items:center;gap:7px;color:var(--muted);font-size:.92rem}
dd {font-weight:550}
.totals {display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px}
.totals>div {padding:12px;background:var(--layer);border-radius:12px}
.totals dt {font-size:.84rem}
.totals dd {font-size:clamp(1.25rem,1rem + 1.4cqi,1.66rem);letter-spacing:-.03em;margin-top:3px}
.totals .icon {color:var(--mint-text)}
.activity {display:grid;gap:8px}
table {width:100%;table-layout:fixed;border-spacing:0;background:var(--well);border-radius:12px;text-align:right;font-size:.94rem}
th,td {padding:9px 14px}
th {font-weight:500;color:var(--muted)}
thead th {font-size:.82rem}
th:first-child {width:54%;text-align:left}
tbody :is(th,td) {border-top:1px solid var(--rule)}
tbody th {font-size:.9rem}
td {font-weight:550}
@container (max-width:25rem) {
  th,td {padding:8px 6px}
  th:first-child {width:50%}
}
.distribution {display:flex;height:12px;border-radius:4px;overflow:hidden;margin:12px 0}
.sizes,.access {display:grid;gap:8px 26px}
.sizes i {width:9px;height:9px;flex:none;border-radius:3px}
.sizes dd {font-size:.91rem}
.access {margin-top:11px}
.access>div:first-child {grid-column:1/-1;background:var(--soft);border-radius:9px;padding:10px 12px}
.access>div:first-child dt,.access>div:first-child dd {color:var(--mint-text)}
@container (min-width:36rem) {
  .totals {grid-template-columns:repeat(4,minmax(0,1fr))}
  .sizes,.access {grid-template-columns:repeat(2,minmax(0,1fr))}
}
</style>
