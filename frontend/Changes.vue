<script setup lang="ts">
import {cutLabel,zone,historyTime,icon,iso,knownUnit,path,prefs,ruleText,type AssetChange,type Change,type Item} from './model'
import TimeEdit from './TimeEdit.vue'
import LineList from './LineList.vue'
defineProps<{rows:Change[];selected?:number}>()
const emit=defineEmits<{open:[id:number]}>()
const names={create:'Добавлена операция',edit:'Операция изменена',void:'Операция удалена',settings:'Настройки счёта',
  move:'Положение в справочнике',timezone:'Прежний часовой пояс',icon:'Галерея иконок',asset:'Настройки валюты',
  add:'Дополнен справочник',remove:'Удалено из справочника',merge:'Объединение в справочнике',bulk:'Массовая правка',
  assign:'Привязка профиля',receipt:'Чек отправлен на разбор'}
function action(row:Change){
  if(row.timeEdit)return 'Правка времени'
  const lines=row.result||row.prior
  if(Array.isArray(lines)&&lines[0]?.kind==='opening')
    return row.action==='void'?'Начальный остаток удалён':row.action==='create'?'Задан начальный остаток':'Начальный остаток изменён'
  if(row.op==='book-fee-account')return 'Счёт комиссии бюджета'
  if(row.op==='book-fee-category')return 'Категория комиссии бюджета'
  if(row.op==='book-exception-tags')return 'Теги исключительных операций'
  if(row.action==='icon')return row.result?(row.prior?'Ссылка на иконку изменена':'Иконка загружена'):'Иконка удалена'
  if(row.action==='settings'&&row.result&&'kind' in row.result){
    return {folder:'Настройки папки',category:'Настройки категории',source:'Настройки источника',tag:'Настройки тега',
      account:names.settings,author:names.settings}[row.result.kind]
  }
  return names[row.action]
}
const stamp=(d:string)=>new Date(d).toLocaleString('ru',{timeZone:zone.value,dateStyle:'medium',timeStyle:'medium'})
const description=(v:Change['prior'])=>v&&'description' in v?v.description||'':''
function summary(v:Item|AssetChange){
  if('code' in v)return [v.name,v.code,'точность '+v.scale,v.crypto?'Крипта':'Фиат',
    v.hidden?'скрыта':'',v.main?'основная':'',v.base?'основная валюта — '+v.base:'',
    v.rule?'с '+iso(v.rule.day)+' — '+ruleText(v.rule):v.rule===null?'нет правила на дату':'',
    v.import?'Импорт '+iso(v.import.first)+' – '+iso(v.import.last)+' · добавлено '+v.import.added+' · заменено '+v.import.changed:'',
    v.day?iso(v.day)+' · '+(v.price?v.price.replace('.',',')+' €':'без ручного курса'):''].filter(Boolean).join(' · ')
  const location='parent' in v?(v.parent?path(v.parent):v.excluded?'Скрытые суммы':v.debt?'Долги':'В корне'):''
  const archive=v.hidden?'В архиве':''
  if(!v.allowed)return [v.name,location,archive,v.position?'Позиция '+v.position:''].filter(Boolean).join(' · ')
  const allowed=v.allowed.map(c=>c==='crypto'?'Криптовалюты':c==='fiat'?'Фиат':knownUnit(c)?.code)
  return [v.name,location,archive,v.preferred?'По умолчанию '+knownUnit(v.preferred)?.code:'Автоматически',
    allowed.join(', ')||'Все валюты',v.through?'Сверено по '+cutLabel(v.through):'Нет отсечки'].filter(Boolean).join(' · ')
}
</script>
<template>
  <details class="change" v-for="row of rows" :key="row.version" :open="selected===row.version">
    <summary @click="if(selected!==undefined){$event.preventDefault();emit('open',row.version)}">
      <strong>{{action(row)}}</strong> <small>{{stamp(row.changed)}} · {{row.actor}}</small>
    </summary>
    <p v-if="row.reason" class="note">{{row.reason}}</p>
    <TimeEdit v-if="row.timeEdit&&prefs.fineTime" :undo-version="row.version"/>
    <template v-for="(v,i) of [row.prior,row.result]" :key="i">
      <div v-if="v&&row.action!=='bulk'">
        <h3>{{i?'Стало':'Было'}}</h3>
        <template v-if="Array.isArray(v)">
          <LineList historical :lines="v.map(line=>({...line,when:historyTime(line)}))"/>
          <p v-for="link in v[0]?.externalLinks" :key="link.url" class="note">{{link.title}} <small>{{link.url}}</small></p>
        </template>
        <p v-else-if="row.action==='assign'">{{v.name}}</p>
        <p v-else class="inline"><img v-if="icon(v.icon)" :src="icon(v.icon)" alt="">{{summary(v)}}</p>
        <p v-if="description(row.prior)!==description(row.result)" class="description">{{description(v)||'Без описания'}}</p>
      </div>
    </template>
  </details>
</template>
