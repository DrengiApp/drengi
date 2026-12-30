<script setup lang="ts">
import {computed,ref} from 'vue'
import {accounts,prefs,state} from './model'
import {destination,details,saving} from './navigation'
import Icon from './Icon.vue'
import Openings from './Openings.vue'
import Picker from './Picker.vue'

const invited=ref(false),opening=ref('')
try{
  invited.value=sessionStorage.getItem('drengi:joined')===state.value!.book.book
  sessionStorage.removeItem('drengi:joined')
}catch{ /* Help remains available in Settings. */ }
const welcome=computed(()=>{
  const s=state.value
  if(s?.viewer.admin&&!s.book.first_operation_at&&!s.book.can_undo)return s.viewer.welcome
})
</script>

<template>
  <aside v-if="invited||welcome" class="welcome panel" aria-label="Первые шаги">
    <button type="button" class="iconbtn dismiss" aria-label="Скрыть подсказку" title="Скрыть подсказку"
      @click="invited?invited=false:prefs.hideWelcome=true"><Icon name="close" :size="17"/></button>
    <template v-if="invited">
      <strong>Ты в общем бюджете</strong>
      <p v-if="!state?.book.first_operation_at">Пока операций нет. Договоритесь, кто проверит
        <a v-bind="destination('balances')" :aria-disabled="saving">начальные остатки</a>.</p>
      <p>Запиши покупку ниже. Она появится в общем <a v-bind="destination('journal')" :aria-disabled="saving">журнале</a>
        и в <a v-bind="destination('report')" :aria-disabled="saving">отчётах</a>.</p>
      <p>Отметь звёздочкой частые счета и категории в <a v-bind="destination('catalog',{tab:'account'})" :aria-disabled="saving">справочниках</a>.
        Избранное у каждого своё.</p>
      <a class="link" href="https://about.drengi.app/ru/docs/model/" target="_blank" rel="noopener noreferrer">Как устроен учёт ↗</a>
    </template>
    <template v-else>
      <div class="flex wrap heading">
        <strong v-if="welcome==='first'">С чего начать</strong>
        <a class="link" v-bind="details({settings:'archive'})" :aria-disabled="saving"><Icon name="upload" :size="16"/>Перенести данные</a>
        <a v-if="welcome==='quick'" class="link" v-bind="destination('catalog')" :aria-disabled="saving">Настроить справочники</a>
      </div>
      <template v-if="welcome==='first'">
        <ol aria-label="Настройка бюджета">
          <li><a class="link" v-bind="destination('catalog',{tab:'asset'})" :aria-disabled="saving">Валюты</a></li>
          <li><a class="link" v-bind="destination('catalog',{tab:'account'})" :aria-disabled="saving">Счета</a></li>
          <li><Picker action="link" create="account" label="Начальные остатки" empty="Начальные остатки"
            :options="accounts" :disabled="saving" model-value="" @pick="opening=$event"/></li>
          <li><a class="link" v-bind="destination('catalog',{tab:'category'})" :aria-disabled="saving">Категории расходов</a></li>
        </ol>
        <p>Запиши покупку ниже. Если счёта или категории нет, нажми «+» при выборе.</p>
      </template>
    </template>
  </aside>
  <Openings v-if="opening" :account="opening" @close="opening=''" @saved="opening=''"/>
</template>

<style scoped>
.welcome {position:relative;container-type:inline-size;padding:10px 14px;font-size:.92rem}
.dismiss {position:absolute;right:6px;top:6px}
.heading {gap:0 12px;padding-right:26px}
.welcome p {margin:5px 0;color:var(--muted)}
.welcome p a {color:var(--mint-text);text-decoration:underline;text-underline-offset:2px}
ol {display:flex;flex-wrap:wrap;gap:0 18px;padding:0;margin:0;list-style:none;counter-reset:step}
li {display:flex;align-items:center;gap:6px;counter-increment:step}
li::before {content:counter(step);color:var(--muted);font-size:.8rem}
li>:deep(.link) {min-height:36px;color:var(--mint-text)}
@container (width < 480px) {
  ol {display:grid;grid-template-columns:repeat(2,minmax(0,1fr));column-gap:12px}
  li>:deep(.link) {min-height:40px}
}
@container (width < 300px) {
  .heading :deep(svg) {display:none}
}
</style>
