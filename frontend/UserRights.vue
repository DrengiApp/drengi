<script setup lang="ts">
import {computed,ref} from 'vue'
import {api,Failure,registration,type InstallationRights,type InstallationRule} from './model'
import Notice from './Notice.vue'

const props=defineProps<{initial:InstallationRights}>()
const emit=defineEmits<{expired:[];reload:[]}>()
const busy=defineModel<boolean>('busy',{required:true})
const current=ref(props.initial)
const saved=ref(false),stale=ref(false),error=ref('')
const actions=[
  {key:'createBooks',title:'Создавать бюджеты',all:'Все пользователи',hint:'Включая создание нового бюджета при импорте.'},
  {key:'inviteUsers',title:'Приглашать новых пользователей',all:'Все администраторы',hint:'Ссылки создают только администраторы бюджета. Приглашать людей с готовым аккаунтом они смогут всегда.'}
] as const
function drafts(data:InstallationRights){
  return actions.map(action=>{
    const {mode,exceptions}=data[action.key]
    // Keep the two drafts separate. Switching modes must never invert the meaning of checked names.
    return {...action,mode,query:'',lists:{owner:[] as string[],selected:mode==='selected'?[...exceptions]:[],all:mode==='all'?[...exceptions]:[]}}
  })
}
const groups=ref(drafts(props.initial))
const changed=computed(()=>groups.value.some(g=>{
  const rule=current.value[g.key],list=g.lists[g.mode]
  return g.mode!==rule.mode || list.length!==rule.exceptions.length || rule.exceptions.some(id=>!list.includes(id))
}))
function filtered(query:string){
  const text=query.trim().toLowerCase()
  return current.value.users.filter(user=>user.login.toLowerCase().includes(text))
}
async function save(){
  if(busy.value||!changed.value||stale.value)return
  busy.value=true;saved.value=false;error.value=''
  const rules:Record<string,InstallationRule>={}
  for(const g of groups.value)rules[g.key]={mode:g.mode,exceptions:g.lists[g.mode]}
  try{
    current.value=await api('saveInstallationRights',{version:current.value.version,...rules})
    groups.value=drafts(current.value)
    saved.value=true
  }catch(e){
    if(e instanceof Failure && e.status===403)emit('expired')
    else{
      stale.value=e instanceof Failure && e.status===409
      error.value=(e as Error).message
    }
  }finally{busy.value=false}
}
</script>

<template>
  <form class="stack rights" method="post" @submit.prevent="save" @change="saved=false">
    <small>Эти права действуют во всех бюджетах установки. У тебя как владельца они есть всегда.</small>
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
        <template v-else>
          <input v-if="current.users.length>6" type="search" v-model="group.query" aria-label="Поиск по логину"
            placeholder="Поиск по логину" autocomplete="off" autocapitalize="none" :spellcheck="false" @keydown.enter.prevent>
          <div class="logins">
            <label v-for="user in filtered(group.query)" :key="user.id" class="flex">
              <input type="checkbox" v-model="group.lists[group.mode]" :value="user.id">
              <bdi>{{user.login}}</bdi>
            </label>
            <small v-if="!filtered(group.query).length">Совпадений нет.</small>
          </div>
        </template>
      </div>
    </fieldset>
    <small>Если отозвать право приглашать новых пользователей, по уже выданным ссылкам можно будет только войти в существующий аккаунт.</small>
    <small v-if="registration!=='invite'" class="warn">Включена свободная регистрация. Создать аккаунт можно и без приглашения.</small>
    <Notice :error="error"/>
    <small v-if="saved" role="status" class="mint">Права сохранены</small>
    <button v-if="stale" type="button" class="soft" @click="emit('reload')">Загрузить актуальные права</button>
    <button v-else type="submit" class="primary" :disabled="busy||!changed">{{busy?'Сохраняю…':'Сохранить'}}</button>
  </form>
</template>

<style scoped>
.rights {gap:16px}
fieldset {min-inline-size:0}
legend {font-size:1.04rem;font-weight:650;padding:0 0 3px}
.radio-options {margin-top:9px;grid-template-columns:repeat(auto-fit,minmax(min(100%,180px),1fr))}
.radio-options label {padding:8px 10px;font-size:.94rem}
.exceptions {margin-top:8px;padding:12px;background:var(--well);border-radius:12px;display:grid;gap:8px}
.logins {max-height:210px;overflow:auto;overscroll-behavior:contain}
.logins label {min-height:44px;padding:6px;overflow-wrap:anywhere}
.logins label+label {border-top:1px solid var(--rule)}
.logins bdi {min-width:0}
.rights .primary {min-height:44px}
</style>
