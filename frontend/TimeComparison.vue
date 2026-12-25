<script setup lang="ts">
import {computed} from 'vue'
import {iso,zone,zoneName,type Line} from './model'
import {sameClock,type TimeResult} from './timeChange'
import LineList from './LineList.vue'

const p=defineProps<{lines:Line[];local:TimeResult;server?:TimeResult}>()
const times=[['wall','На часах'],['occurredAt','Момент UTC'],['localTime','В журнале']] as const
const groups=computed(()=>{
  const results=p.server?[p.local,p.server]:[p.local]
  const shared=results.every(r=>r.lines.every(l=>sameClock(l.before,r.lines[0].before)&&sameClock(l.after,r.lines[0].after)))
  return (shared?p.lines.slice(0,1):p.lines).map((l,i)=>{
    const here=p.local.lines[i], remote=p.server?.lines[i]
    const clocks=remote?[[here.after,remote.after]]:[[here.before,here.after]]
    if(remote&&!sameClock(here.before,remote.before))clocks.unshift([here.before,remote.before])
    return {lines:shared?p.lines:[l],clocks}
  })
})
</script>
<template>
  <div class="clock-comparison" v-for="group in groups" :key="group.lines[0].id">
    <LineList :lines="group.lines" hide-time/>
    <table v-for="(pair,n) in group.clocks" :key="n" aria-label="Сравнение времени" aria-live="polite">
      <thead><tr>
        <th>{{server?(n===group.clocks.length-1?'Станет':'Было'):''}}</th>
        <th scope="col">{{server?'На устройстве':'Было'}}</th>
        <th scope="col">{{server?'На сервере':'Станет'}}</th>
      </tr></thead>
      <tbody>
        <tr>
          <th scope="row">Пояс</th>
          <td v-for="(t,i) in pair" :key="i">
            <template v-if="t">
              {{t.calculatedOffset?'Время из архива':t.recordedZone?zoneName(t.recordedZone):'Смещение'}}
              <small>{{t.recordedOffset?(t.calculatedOffset?'Расчётное ':'')+'UTC'+t.recordedOffset:'Смещение неизвестно'}}</small>
            </template>
            <template v-else>—</template>
          </td>
        </tr>
        <tr v-for="[key,name] in times" :key="key">
          <th scope="row">{{name}}<small v-if="key==='localTime'">{{zoneName(zone)}}</small></th>
          <td v-for="(t,i) in pair" :key="i">
            <template v-if="t">
              <strong>{{t[key].slice(11,19)}}</strong> <small>{{iso(t[key])}}</small>
            </template>
            <template v-else>—</template>
          </td>
        </tr>
      </tbody>
    </table>
  </div>
</template>
