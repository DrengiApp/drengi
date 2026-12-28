<script lang="ts">
import type {ApiKey} from './model'
export const scopes={identity:'Только проверка подключения',catalog:'Справочники без остатков',balances:'Справочники, остатки и курсы',ledger:'Весь учёт, включая операции и выписки'}
export const actions={create:'Создавать',update:'Редактировать',void:'Отменять'}
export const catalogActions={create:'Добавлять',update:'Редактировать',delete:'Удалять'}
export const canMerge=(rights:ApiKey['catalogWrites'])=>rights.includes('create')&&rights.includes('delete')
</script>

<script setup lang="ts">
import {useId} from 'vue'
defineProps<{busy:boolean;mcp?:boolean}>()
const id=useId()
const scope=defineModel<ApiKey['scope']>('scope',{required:true})
const writes=defineModel<ApiKey['writes']>('writes',{required:true})
const catalogWrites=defineModel<ApiKey['catalogWrites']>('catalogWrites',{required:true})
function resetRights(){
  writes.value=[]
  catalogWrites.value=[]
}
</script>

<template>
  <fieldset class="scopes" :disabled="busy">
    <legend>Что разрешить читать</legend>
    <label v-for="(label,value) in scopes" :key="value" class="flex" :for="id+value">
      <input type="radio" name="scope" :id="id+value" v-model="scope" :value="value" @change="resetRights">
      {{label}}
    </label>
    <small v-if="scope==='ledger'">Включая статусы чеков, взаиморасчёты и встречные выписки с доступными примечаниями.</small>
  </fieldset>
  <template v-if="scope!=='identity'">
    <fieldset class="scopes rights" :disabled="busy">
      <legend>Операции</legend>
      <template v-for="(label,value) in actions" :key="value">
        <label v-if="scope==='ledger'||value==='create'" class="flex">
          <input type="checkbox" name="writes" v-model="writes" :value="value" :aria-label="label+' операции'">
          {{label}}
        </label>
      </template>
      <small v-if="writes.includes('update')||writes.includes('void')">Права действуют и для операций других участников.</small>
      <small v-else-if="scope!=='ledger'">Для правки и отмены нужен доступ ко всему учёту.</small>
      <small v-if="writes.includes('create')||writes.includes('update')" aria-live="polite">
        <template v-if="writes.includes('create')">Можно отправлять чеки отдельно или с новым расходом. По отдельному чеку Дреньги могут сами записать расход. </template>
        <template v-if="writes.includes('update')">Можно прикладывать чеки к уже записанным расходам. </template>
        При разборе Дреньги могут запросить данные у налоговой и использовать ИИ, если он разрешён.
      </small>
    </fieldset>
    <fieldset class="scopes rights" :disabled="busy">
      <legend>Справочники</legend>
      <label v-for="(label,value) in catalogActions" :key="value" class="flex">
        <input type="checkbox" name="catalogWrites" v-model="catalogWrites" :value="value" :aria-label="label+' элементы справочников'">
        {{label}}
      </label>
      <small v-if="mcp" aria-live="polite">
        <template v-if="catalogWrites.includes('create')">Можно добавлять счета, папки, категории, источники доходов, валюты, теги и иконки. </template>
        <template v-if="catalogWrites.includes('update')">Можно менять названия, описания и иконки счетов и папок, а также публичные ссылки на иконки. Замена картинки в галерее видна везде, где она используется. </template>
        <template v-if="catalogWrites.includes('delete')">Через MCP можно удалить только свободные иконки. </template>
        Любой, у кого есть ссылка на иконку, может открыть её без входа.
      </small>
      <small v-else aria-live="polite">Счета, категории, источники доходов, валюты, иконки и теги.<template v-if="catalogWrites.includes('update')"> Можно менять основную валюту, ограничения счетов, иконки и публичные ссылки на них.</template>
        <template v-if="catalogWrites.includes('delete')"> Неиспользуемые элементы можно удалить навсегда.</template>
        <strong v-if="canMerge(catalogWrites)"> Добавление и удаление вместе разрешают объединять дубли. Во всех операциях ссылки на дубль заменятся, сам дубль удалится.</strong>
      </small>
    </fieldset>
  </template>
  <small v-if="!writes.length&&!catalogWrites.length">{{mcp?'Подключение без права записи.':'Ключ сможет только читать данные.'}}</small>
</template>

<style scoped>
.scopes {min-width:0}
.scopes legend {font-weight:600}
.scopes label {min-height:44px;cursor:pointer;gap:10px}
.rights {display:flex;flex-wrap:wrap;column-gap:9px}
.rights label {gap:6px}
.rights small {flex-basis:100%}
.scopes input[type=radio] {width:1.2rem;height:1.2rem}
</style>
