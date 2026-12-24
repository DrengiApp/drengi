<script setup lang="ts">
import {computed,ref} from 'vue'
import {account,api,books,bookTint,bookUrl,currencyList,prefs,savePreferences,state,useSession} from './model'
import Icon from './Icon.vue'
import Modal from './Modal.vue'
import Picker from './Picker.vue'
import Notice from './Notice.vue'
import BookId from './BookId.vue'

const p=defineProps<{draft?:boolean}>()
const emit=defineEmits<{close:[]}>()
const form=ref(false), busy=ref(false), error=ref(''), listError=ref('')
const name=ref(''), bookId=ref(''), profile=ref(''), main=ref('eur')
const created=ref('')
const choices=computed(()=>books.value.map(b=>({...b,tint:bookTint(b.book===state.value?.book.book?prefs.headerColor:b.headerColor)})))
function open(){
  name.value=bookId.value=error.value=''
  form.value=true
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
    const result=await api('createBook',{name:name.value,bookId:bookId.value,profile:profile.value,main:main.value})
    if(!p.draft){await choose(bookId.value||result.book);return}
    created.value=result.book;profile.value=''
    form.value=false;await refresh()
  }catch(e){error.value=(e as Error).message}
  finally{busy.value=false}
}
</script>
<template>
  <div class="stack book-menu">
    <Notice :error="listError"/>
    <small v-if="draft">{{created?'Бюджет создан. ':''}}Другой бюджет откроется в новой вкладке. Черновик останется здесь.</small>
    <div v-if="books.length" class="people-list">
      <template v-for="b in choices" :key="b.book">
        <a class="between identity" :class="{colored:b.tint}" :style="b.tint" :href="bookUrl(b.book)" :aria-current="state?.book.book===b.book?'true':undefined"
          :target="draft&&b.book!==state?.book.book?'_blank':undefined" rel="noopener"
          @click.exact="choose(b.book,$event)">
          <Icon name="wallet" class="book-icon" :size="20"/>
          <span><strong>{{b.name}}</strong><small>{{b.profile}} · {{b.admin?'Администратор':'Участник'}}</small></span>
          <Icon v-if="state?.book.book===b.book" name="check"/>
          <small v-else-if="created===b.book" class="mint">Создан</small>
          <Icon v-else name="next" :size="15"/>
        </a>
      </template>
    </div>
    <p v-else-if="account?.canCreateBook">Пока нет доступных бюджетов. Создай свой или открой ссылку с приглашением.</p>
    <p v-else>Пока нет доступных бюджетов. Открой ссылку с приглашением или попроси владельца установки разрешить создание бюджетов.</p>
    <button v-if="account?.canCreateBook" class="primary" @click="open"><Icon name="add"/>Создать бюджет</button>
  </div>
  <Modal v-if="form && account?.canCreateBook" title="Новый бюджет" :busy="busy" @close="form=false">
    <form class="stack" method="post" @submit.prevent="save">
      <label class="field">Название бюджета
        <input name="budget" required maxlength="80" v-model="name" autocomplete="off" placeholder="Например, Семья">
      </label>
      <BookId v-model="bookId" :busy="busy"/>
      <label class="field">Моё имя в новом бюджете
        <input name="nickname" required maxlength="80" v-model="profile" autocomplete="nickname">
      </label>
      <div class="field">
        <span>Основная валюта</span>
        <Picker v-model="main" label="Основная валюта нового бюджета" :options="currencyList"/>
      </div>
      <small>Начнёшь с пустого журнала, наличных и карты. Других участников можно пригласить позже.</small>
      <Notice :error="error"/>
      <button type="submit" class="primary" :disabled="busy">{{draft?'Создать бюджет':'Создать и открыть'}}</button>
    </form>
  </Modal>
</template>
