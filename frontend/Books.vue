<script setup lang="ts">
import {ref} from 'vue'
import {account,api,books,bookUrl,bootstrap,currencyList,local,savePreferences,state,toast,useSession} from './model'
import Icon from './Icon.vue'
import Modal from './Modal.vue'
import Picker from './Picker.vue'
import Notice from './Notice.vue'
import Credentials from './Credentials.vue'
import BookLogin from './BookLogin.vue'

const p=defineProps<{draft?:boolean}>()
const emit=defineEmits<{close:[];people:[]}>()
const form=ref<'create'|'rename'|'account'>(), busy=ref(false), error=ref(''), listError=ref('')
const name=ref(''), bookLogin=ref(''), profile=ref(''), main=ref('eur')
const titles={create:'Новый бюджет',rename:'Название и адрес бюджета',account:'Мой аккаунт'}
const created=ref('')
let previous='', previousLogin:string|null=null, initialLogin=''
function open(value:keyof typeof titles){
  error.value=''
  const current=value==='rename'?state.value:undefined
  previous=current?.book.name??''
  previousLogin=current?.viewer.bookLogin??null
  initialLogin=previousLogin??(current?.book.book==='personal'?'personal':'')
  bookLogin.value=initialLogin
  name.value=previous
  form.value=value
}
async function refresh(){
  listError.value=''
  try{useSession(await api('session'))}catch(e){listError.value=(e as Error).message}
}
void refresh()
async function choose(id:string,event?:MouseEvent){
  if(p.draft&&id!==state.value?.book.book)return
  event?.preventDefault()
  if(id===state.value?.book.book){emit('close');return}
  await savePreferences()
  location.assign(bookUrl(id))
}
async function save(){
  if(busy.value)return
  error.value='';busy.value=true
  try{
    if(form.value==='create'){
      const result=await api('createBook',{name:name.value,bookLogin:bookLogin.value,profile:profile.value,main:main.value})
      if(!p.draft){await choose(result.book);return}
      created.value=result.book;profile.value=''
    }else{
      await api('renameBook',{name:name.value,previous,bookLogin:bookLogin.value,previousLogin})
      await bootstrap();toast('Настройки бюджета сохранены')
    }
    form.value=undefined;await refresh()
  }catch(e){error.value=(e as Error).message}
  finally{busy.value=false}
}
</script>
<template>
  <div class="stack book-menu">
    <button class="between identity" @click="open('account')">
      <Icon name="person" :size="20"/>
      <span><strong>{{account?.login||'Локальный владелец'}}</strong><small>Мой аккаунт · Логин и пароль</small></span>
      <Icon name="next" :size="15"/>
    </button>
    <Notice :error="listError"/>
    <small v-if="draft">{{created?'Бюджет создан. ':''}}Другой бюджет откроется в новой вкладке. Черновик останется здесь.</small>
    <div v-if="books.length" class="people-list">
      <template v-for="b in books" :key="b.book">
        <a class="between identity" :href="bookUrl(b.book)" :aria-current="state?.book.book===b.book?'true':undefined"
          :target="draft&&b.book!==state?.book.book?'_blank':undefined" rel="noopener"
          @click.exact="choose(b.book,$event)">
          <Icon name="wallet" :size="20"/>
          <span><strong>{{b.name}}</strong><small>{{b.profile}} · {{b.admin?'Администратор':'Участник'}}</small></span>
          <Icon v-if="state?.book.book===b.book" name="check"/>
          <small v-else-if="created===b.book" class="mint">Создан</small>
          <Icon v-else name="next" :size="15"/>
        </a>
      </template>
    </div>
    <p v-else>Пока нет доступных бюджетов. Создай свой или открой ссылку с приглашением.</p>
    <button class="primary" @click="open('create')"><Icon name="add"/>Создать бюджет</button>
    <template v-if="state">
      <h3>{{state.book.name}}</h3>
      <button class="soft" @click="emit('people')"><Icon name="people"/>Участники и приглашения</button>
      <button class="soft" v-if="state.viewer.admin" @click="open('rename')"><Icon name="edit"/>{{titles.rename}}</button>
    </template>
    <button class="link" v-else @click="api('logout').catch(e=>listError=e.message)">Выйти из аккаунта</button>
  </div>
  <Modal v-if="form" :title="titles[form]" :busy="busy" @close="form=undefined">
    <template v-if="form==='account'">
      <p>Один вход для всех твоих бюджетов. Имя и аватар меняются отдельно в каждом.</p>
      <small v-if="local && account?.launcher">Твой личный файл Drengi.html продолжит открывать этот аккаунт. Не пересылай файл.</small>
      <Credentials mode="credentials" @busy="busy=$event" @done="form=undefined;toast('Логин и пароль сохранены')"/>
    </template>
    <form v-else class="stack" method="post" @submit.prevent="save">
      <label class="field">Название бюджета
        <input name="budget" required maxlength="80" v-model="name" autocomplete="off" placeholder="Например, Семья">
      </label>
      <BookLogin v-model="bookLogin" :assigned="!!initialLogin" :locked="form==='rename'&&state?.viewer.loginLocked" :busy="busy"/>
      <template v-if="form==='create'">
        <label class="field">Моё имя в новом бюджете
          <input name="nickname" required maxlength="80" v-model="profile" autocomplete="nickname">
        </label>
        <div class="field">
          <span>Основная валюта</span>
          <Picker v-model="main" label="Основная валюта нового бюджета" :options="currencyList"/>
        </div>
        <small>Начнёшь с пустого журнала, наличных и карты. Других участников можно пригласить позже.</small>
      </template>
      <Notice :error="error"/>
      <button type="submit" class="primary" :disabled="busy">{{form==='rename'?'Сохранить':draft?'Создать бюджет':'Создать и открыть'}}</button>
    </form>
  </Modal>
</template>
