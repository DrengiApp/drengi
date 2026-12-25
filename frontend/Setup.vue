<script setup lang="ts">
import {nextTick,reactive,ref,watch} from 'vue'
import {api,currencyList,dark,Failure,openNewAccount,zoneOptions} from './model'
import Credentials from './Credentials.vue'
import BookId from './BookId.vue'
import Notice from './Notice.vue'
import Picker from './Picker.vue'

const heading=ref<HTMLHeadingElement>(), codeInput=ref<HTMLInputElement>()
const code=ref(''), budget=ref(false), busy=ref(false), complete=ref(false)
const error=ref(''), badCode=ref(false)
const fields=reactive({name:'Личный бюджет',bookId:'',profile:'',firstAccount:'Наличные',main:'eur',timezone:''})
let credentials:{login:string;password:string}
watch(budget,second=>{
  document.title=(second?'Первый бюджет':'Аккаунт владельца')+' · Настройка Дренег'
},{immediate:true})
function changeStep(second:boolean){
  budget.value=second
  error.value=''
  nextTick(()=>heading.value?.focus())
}
function prepare(data:typeof credentials){
  credentials=data
  changeStep(true)
}
async function save(){
  if(busy.value)return
  error.value='';busy.value=true
  try{
    const result=await api('setup',{...credentials,...fields,timezone:fields.timezone||null,code:code.value.replace(/[\s-]/g,''),theme:dark.value?'dark':'light'})
    openNewAccount(fields.bookId||result.book)
  }catch(e){
    if(e instanceof Failure){
      complete.value=e.status===410
      badCode.value=e.status===403
      if(badCode.value||e.extras.step==='account'){
        changeStep(false)
        if(badCode.value)nextTick(()=>codeInput.value?.select())
      }
    }
    error.value=(e as Error).message
  }finally{busy.value=false}
}
</script>
<template>
  <template v-if="complete">
    <h1>Дреньги уже настроены</h1>
    <a class="primary" href="/">Перейти ко входу</a>
  </template>
  <template v-else>
    <div class="setup-heading">
      <small class="mint">Первый запуск · Шаг {{budget?2:1}} из 2</small>
      <h1 id="step" ref="heading" tabindex="-1">{{budget?'Первый бюджет':'Аккаунт владельца'}}</h1>
    </div>
    <Notice :error="error"/>
    <Credentials v-show="!budget" mode="setup" aria-labelledby="step" @prepare="prepare">
      <div class="field">
        <label for="setup-code">Код установки</label>
        <small id="code-help">Вставь 16 знаков из консоли сервера. Код действует 15 минут.</small>
        <input id="setup-code" ref="codeInput" v-model="code" type="text" name="code" autocomplete="off"
          data-1p-ignore data-bwignore="true" data-lpignore="true" data-protonpass-ignore="true" data-form-type="other"
          required pattern="(?:[\s\-]*[a-fA-F0-9]){16}[\s\-]*" title="16 знаков от 0 до 9 и от A до F"
          :aria-invalid="badCode||undefined" aria-describedby="code-help" enterkeyhint="next"
          :spellcheck="false" autocorrect="off" autocapitalize="none" @input="badCode=false;error=''">
        <details :open="badCode">
          <summary>Как получить новый код?</summary>
          <p>Выполни в каталоге Дренег на сервере</p>
          <code>bin/drengi server code</code>
        </details>
      </div>
    </Credentials>
    <form v-if="budget" class="stack credentials" method="post" action="/api/setup" aria-labelledby="step" :aria-busy="busy" @submit.prevent="save">
      <div class="field">
        <label for="setup-budget">Название бюджета</label>
        <input id="setup-budget" name="budget" v-model="fields.name" required maxlength="80" pattern=".*\S.*" autocomplete="off" enterkeyhint="next">
      </div>
      <BookId v-model="fields.bookId" :busy="busy"/>
      <div class="field">
        <label for="setup-profile">Моё имя в бюджете</label>
        <small id="profile-help">Это имя увидят другие участники бюджета.</small>
        <input id="setup-profile" name="profile" v-model="fields.profile" required maxlength="80" pattern=".*\S.*"
          aria-describedby="profile-help" autocomplete="nickname" enterkeyhint="next">
      </div>
      <div class="field">
        <label for="setup-account">Первый счёт</label>
        <input id="setup-account" name="firstAccount" v-model="fields.firstAccount" required maxlength="80" pattern=".*\S.*" autocomplete="off">
      </div>
      <div class="field">
        <span>Основная валюта</span>
        <Picker v-model="fields.main" label="Основная валюта" :options="currencyList" :disabled="busy"/>
      </div>
      <div class="field">
        <span>Часовой пояс</span>
        <Picker v-model="fields.timezone" label="Часовой пояс" :options="zoneOptions" empty="По умолчанию (по устройству)" glyph="time" :disabled="busy"/>
      </div>
      <small>Бюджет откроется с пустым журналом. Импорт и приглашения доступны в настройках.</small>
      <div class="flex setup-actions">
        <button type="button" class="soft" :disabled="busy" @click="changeStep(false)">Назад</button>
        <button type="submit" class="primary" :disabled="busy">{{busy?'Создаю…':'Создать и открыть'}}</button>
      </div>
    </form>
  </template>
</template>
