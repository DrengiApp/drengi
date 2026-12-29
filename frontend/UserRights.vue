<script setup lang="ts">
import {computed,ref} from 'vue'
import {api,Failure,registration,type InstallationRights,type InstallationRule} from './model'
import Notice from './Notice.vue'
import UserList from './UserList.vue'

const props=defineProps<{initial:InstallationRights}>()
const emit=defineEmits<{expired:[]}>()
const busy=defineModel<boolean>('busy',{required:true})
const current=ref(props.initial)
const saved=ref(false),stale=ref(false),error=ref('')
const actions=[
  {key:'createBooks',title:'Создавать бюджеты',all:'Все пользователи',hint:'Включая создание нового бюджета при импорте.'},
  {key:'inviteUsers',title:'Приглашать новых пользователей',all:'Все администраторы',hint:'В свои бюджеты. Приглашать людей с готовым аккаунтом администраторы могут всегда. Ссылку без бюджета выдаёт только владелец установки.'}
] as const
function drafts(data:InstallationRights){
  return actions.map(action=>{
    const {mode,exceptions}=data[action.key]
    // Keep the two drafts separate. Switching modes must never invert the meaning of checked names.
    return {...action,mode,lists:{owner:[] as string[],selected:mode==='selected'?[...exceptions]:[],all:mode==='all'?[...exceptions]:[]}}
  })
}
const groups=ref(drafts(props.initial))
const changed=computed(()=>groups.value.some(g=>{
  const rule=current.value[g.key],list=g.lists[g.mode]
  return g.mode!==rule.mode || list.length!==rule.exceptions.length || rule.exceptions.some(id=>!list.includes(id))
}))
async function save(reload=false){
  if(busy.value||(!reload && (!changed.value||stale.value)))return
  busy.value=true;saved.value=false;error.value=''
  const rules:Record<string,InstallationRule>={}
  for(const g of groups.value)rules[g.key]={mode:g.mode,exceptions:g.lists[g.mode]}
  try{
    current.value=reload?await api('installationRights'):await api('saveInstallationRights',{version:current.value.version,...rules})
    groups.value=drafts(current.value)
    stale.value=false
    saved.value=!reload
  }catch(e){
    if(e instanceof Failure && e.status===403)emit('expired')
    else{
      if(e instanceof Failure && e.status===409)stale.value=true
      error.value=(e as Error).message
    }
  }finally{busy.value=false}
}
</script>

<template>
  <form class="stack rights" method="post" @submit.prevent="save()" @change="saved=false">
    <small>Эти права действуют во всех бюджетах установки. У тебя как владельца они есть всегда.</small>
    <details v-if="current.users.length && groups.every(g=>g.mode==='owner')">
      <summary>Другие пользователи · {{current.users.length}}</summary>
      <UserList :users="current.users"/>
    </details>
    <fieldset v-for="group in groups" :key="group.key" :disabled="busy||stale">
      <legend>{{group.title}}</legend>
      <small>{{group.hint}}</small>
      <div class="radio-options">
        <label><input type="radio" :name="group.key" v-model="group.mode" value="owner">Только владелец</label>
        <label><input type="radio" :name="group.key" v-model="group.mode" value="selected">Только выбранные</label>
        <label><input type="radio" :name="group.key" v-model="group.mode" value="all">{{group.all}}</label>
      </div>
      <div v-if="group.mode!=='owner'" class="exceptions">
        <div class="between">
          <strong :class="group.mode==='all'?'negative':'mint'">{{group.mode==='all'?'Запретить':'Разрешить'}}</strong>
          <small>Выбрано {{group.lists[group.mode].length}} из {{current.users.length}}</small>
        </div>
        <small v-if="!current.users.length">Пока нет других личных аккаунтов.</small>
        <UserList v-else :users="current.users" v-model="group.lists[group.mode]"/>
      </div>
    </fieldset>
    <small>Если отозвать у администратора право приглашать новых пользователей, вступить в бюджет по его ссылкам смогут только те, у кого уже есть аккаунт.</small>
    <small v-if="registration!=='invite'" class="warn">Включена свободная регистрация.
      {{current.createBooks.mode==='all'?'Новые пользователи смогут сразу создать первый бюджет.':'Чтобы новички сразу создали первый бюджет, выбери «Создавать бюджеты → Все пользователи» и сохрани права.'}}
    </small>
    <Notice :error="error"/>
    <small v-if="saved" role="status" class="mint">Права сохранены</small>
    <button v-if="stale" type="button" class="soft" :disabled="busy" @click="save(true)">Загрузить актуальные права</button>
    <button v-else type="submit" class="primary" :disabled="busy||!changed">Сохранить права</button>
  </form>
</template>

<style scoped>
.rights {gap:16px}
fieldset {min-inline-size:0}
legend {font-size:1.04rem;font-weight:650;padding:0 0 3px}
.radio-options {margin-top:9px;grid-template-columns:repeat(auto-fit,minmax(min(100%,180px),1fr))}
.radio-options label {padding:8px 10px;font-size:.94rem}
.exceptions {margin-top:8px;padding:12px;background:var(--well);border-radius:12px;display:grid;gap:8px}
summary {padding:10px 0;cursor:pointer}
.rights .primary {min-height:44px}
</style>
