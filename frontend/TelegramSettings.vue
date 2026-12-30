<script setup lang="ts">
import {computed,nextTick,ref,useId} from 'vue'
import {api,Failure,local,registration,telegramChat,telegramLogin,type TelegramBot,type TelegramConfig} from './model'
import Icon from './Icon.vue'
import Notice from './Notice.vue'

const props=defineProps<{config:TelegramConfig}>()
const emit=defineEmits<{expired:[]}>()
const busy=defineModel<boolean>('busy',{required:true})
const saved=ref(props.config)
const step=ref<'token'|'options'|'summary'|'remove'>(saved.value.bot?'summary':'token')
const token=ref(''),secret=ref(''),error=ref(''),message=ref('')
const copyState=ref<'copied'|'manual'>(),address=ref<HTMLElement>()
const bot=ref<TelegramBot|null>(saved.value.bot)
const login=ref(false),chat=ref(false)
const keepSecret=computed(()=>saved.value.login && saved.value.bot?.id===bot.value?.id)
const id=useId(), heading=ref<HTMLElement>()
const redirectUri=new URL('/auth/telegram',location.origin)
function show(next:typeof step.value,notice=''){
  step.value=next
  error.value=''
  copyState.value=undefined
  message.value=notice
  if(next!=='options')secret.value=''
  if(next!=='options' && next!=='token')token.value=''
  nextTick(()=>heading.value?.focus())
}
function edit(){
  bot.value=saved.value.bot
  login.value=saved.value.login
  chat.value=saved.value.chat
  show('options')
}
async function copy(){
  try{
    await navigator.clipboard.writeText(redirectUri.href)
    copyState.value='copied'
  }catch{
    const target=address.value
    if(!target)return
    target.focus()
    window.getSelection()?.selectAllChildren(target)
    copyState.value='manual'
  }
}
async function submit(){
  if(busy.value)return
  busy.value=true
  error.value=message.value=''
  const version=saved.value.version
  try{
    if(step.value==='remove'){
      saved.value=await api('telegramRemove',{version})
      bot.value=null
      login.value=false;chat.value=false
      show('token','Настройки Telegram удалены')
    }else if(step.value==='options'){
      saved.value=await api('telegramSave',{version,botId:bot.value!.id,token:token.value||undefined,
        login:login.value,chat:chat.value,clientSecret:login.value&&secret.value||undefined})
      bot.value=saved.value.bot
      show('summary','Настройки сохранены')
    }else{
      const {bot:checked}=await api('telegramCheck',{version,token:step.value==='token'?token.value:undefined})
      bot.value=checked
      if(step.value==='token'){
        if(saved.value.bot){login.value=saved.value.login;chat.value=saved.value.chat}
        show('options')
      }else message.value='Токен действителен'
    }
    telegramLogin.value=saved.value.enabled
    telegramChat.value=saved.value.chatting
    registration.value=saved.value.registration
  }catch(e){
    if(e instanceof Failure && e.status===403)emit('expired')
    else error.value=(e as Error).message
  }finally{busy.value=false}
}
</script>

<template>
  <form class="stack telegram" method="post" autocomplete="off" :aria-busy="busy" @submit.prevent="submit">
    <p v-if="saved.telegramOnly" class="warn">Аккаунтов только с Telegram — {{saved.telegramOnly}}. Если отключить вход, эти пользователи не смогут войти снова. Сначала попроси их добавить {{!local && saved.passkeys!=='off'?'ключ доступа или ':''}}логин и пароль в настройках.</p>
    <template v-if="step==='token'">
      <h3 ref="heading" tabindex="-1">{{saved.bot?'Замена токена':'Выбери бота'}} <small>1 из 2</small></h3>
      <p>В <a class="mint" href="https://t.me/BotFather" target="_blank" rel="noopener noreferrer">@BotFather</a>
        выбери своего бота или отправь <strong translate="no">/newbot</strong> и задай имя и адрес нового бота.</p>
      <div class="field">
        <label :for="id+'token'">Токен бота</label>
        <small :id="id+'help'">Скопируй токен из BotFather. Для проверки Дреньги отправят его только в Telegram.</small>
        <input :id="id+'token'" v-model.trim="token" name="botToken" type="password" autocomplete="off"
          data-1p-ignore data-bwignore="true" data-lpignore="true" data-protonpass-ignore="true" data-form-type="other"
          required maxlength="145" :aria-describedby="id+'help'" :disabled="busy" @input="error=''">
      </div>
    </template>
    <template v-else-if="step==='remove'">
      <h3 ref="heading" tabindex="-1">Удалить настройки @{{saved.bot?.username}}?</h3>
      <p v-if="saved.enabled" class="warn">Вход через Telegram перестанет работать для всех. Предупреди участников, чтобы они настроили запасной вход.</p>
      <p>Дреньги удалят сохранённые секреты этой установки. Сам бот останется в Telegram.
        Отозвать токен можно в BotFather.</p>
    </template>
    <template v-else-if="bot">
      <div class="bot flex">
        <Icon name="send" :size="26"/>
        <div>
          <h3 ref="heading" tabindex="-1">{{bot.name}}</h3>
          <small translate="no">@{{bot.username}} · Client ID {{bot.id}}</small>
        </div>
      </div>
      <template v-if="step==='summary'">
        <small v-if="saved.login && !saved.enabled" class="warn">Для включения входа после обновления открой «Изменить настройки» и сохрани их заново.</small>
        <small v-if="saved.login && saved.chat && !saved.chatting" class="warn">Для запуска чата после обновления открой «Изменить настройки» и сохрани их заново.</small>
        <div class="between"><span>Токен бота</span><strong class="mint">Сохранён</strong></div>
        <div class="between"><span>Client Secret</span><strong :class="{mint:saved.login}">{{saved.login?'Сохранён':'Не задан'}}</strong></div>
        <div class="between"><span>Назначение</span><strong>{{saved.chatting?'Вход и чат':saved.login?'Вход':'Чат без входа недоступен'}}</strong></div>
      </template>
      <template v-else>
        <p v-if="saved.bot && saved.bot.id!==bot.id" class="warn">После сохранения этот бот заменит @{{saved.bot.username}}. Старые секреты будут удалены.</p>
        <fieldset :disabled="busy">
          <legend>Для чего нужен бот <small v-if="token">2 из 2</small></legend>
          <label class="inline"><input name="login" type="checkbox" v-model="login" @change="secret=error='';copyState=undefined">Вход через Telegram</label>
          <label class="inline"><input name="chat" type="checkbox" v-model="chat" @change="error=''">Работа с бюджетами в личном чате</label>
        </fieldset>
        <small v-if="chat && !login">Чтобы бот отвечал в личном чате, включи вход через того же бота.</small>
        <small v-if="saved.chatting && (!login || !chat || saved.bot?.id!==bot.id)" class="warn">Доступ участников через чат будет отозван во всех бюджетах.</small>
        <small v-if="saved.enabled && (!login || saved.bot?.id!==bot.id)" class="warn">Проверь, что у участников есть запасной вход. Текущие попытки входа прервутся. Привязки останутся.</small>
        <template v-if="login">
          <p>В <a class="mint" href="https://t.me/BotFather" target="_blank" rel="noopener noreferrer">@BotFather</a> выбери этого бота и открой <strong lang="en">Login Widget</strong>.
            Сверь Client ID. В разделе <strong lang="en">Redirect URIs</strong> нажми <strong lang="en">Add a Redirect URI</strong> и вставь адрес целиком.</p>
          <div class="redirect between">
            <div>
              <small>Адрес возврата<span role="status" class="mint">{{copyState==='copied'?' · Скопировано':''}}</span></small>
              <code ref="address" tabindex="-1" translate="no">{{redirectUri.origin}}<wbr>{{redirectUri.pathname}}</code>
              <small v-if="copyState==='manual'" role="status">Скопируй выделенный адрес вручную.</small>
            </div>
            <button type="button" class="iconbtn" aria-label="Скопировать адрес возврата" @click="copy">
              <Icon :name="copyState==='copied'?'check':'copy'"/>
            </button>
          </div>
          <small v-if="local">Это локальный адрес. Для входа с другого устройства понадобится установка с HTTPS.</small>
          <small>Для Дренег заполнять <span lang="en">Trusted Origins</span> не нужно. В <span lang="en">Advanced</span> оставь RS256. Client Secret проверяется при входе.</small>
          <div class="field">
            <label :for="id+'secret'">Client Secret</label>
            <small :id="id+'hint'">{{keepSecret?'Оставь пустым, чтобы сохранить прежний секрет.':'Скопируй из Login Widget. После сохранения секрет нельзя будет посмотреть.'}}</small>
            <input :id="id+'secret'" v-model.trim="secret" name="clientSecret" type="password" autocomplete="off"
              data-1p-ignore data-bwignore="true" data-lpignore="true" data-protonpass-ignore="true" data-form-type="other"
              :aria-describedby="id+'hint'" :required="!keepSecret" maxlength="512" :disabled="busy" @input="error=''">
          </div>
        </template>
        <small v-else-if="keepSecret" class="negative">При сохранении Client Secret будет удалён.</small>
      </template>
    </template>
    <small v-if="step==='options' && chat && login">Для чата нужен отдельный бот этой установки без вебхука и других получателей сообщений. Каждый участник разрешает доступ в «Я в бюджете → Предпочтения».</small>
    <small class="mint" role="status">{{message}}</small>
    <Notice :error="error"/>
    <button v-if="step==='remove'" type="button" class="soft" :disabled="busy" @click="show('summary')">Отмена</button>
    <button type="submit" :class="step==='remove'?'danger':step==='summary'?'soft':'primary'" :disabled="busy">
      {{busy?'Подожди…':step==='remove'?'Удалить настройки':step==='options'?'Сохранить настройки':'Проверить токен'}}
    </button>
    <template v-if="step==='summary'">
      <button type="button" class="primary" :disabled="busy" @click="edit">Изменить настройки</button>
      <div class="between wrap">
        <button type="button" class="link" :disabled="busy" @click="show('token')">Заменить токен</button>
        <button type="button" class="link negative" :disabled="busy" @click="show('remove')">Удалить настройки</button>
      </div>
    </template>
    <div v-else-if="step!=='remove'" class="between wrap">
      <button v-if="step==='options' && token" type="button" class="link" :disabled="busy" @click="show('token')">К токену</button>
      <button v-if="saved.bot" type="button" class="link" :disabled="busy" @click="bot=saved.bot;show('summary')">Отмена</button>
    </div>
  </form>
</template>

<style scoped>
.telegram {overflow-wrap:anywhere;gap:12px}
.telegram :is(button,input:not([type=checkbox])) {min-height:48px}
.telegram a {text-decoration:underline;text-underline-offset:3px}
.telegram small:not(.field small) {font-size:.9rem}
h3 small,legend small {margin-left:8px;font-weight:400}
.bot,.redirect {background:var(--layer);border-radius:12px;padding:12px}
.bot .icon {color:var(--sky);margin-inline:4px}
.bot small {display:block;margin-top:3px}
fieldset {display:grid}
legend {font-weight:600}
label.inline {min-height:44px}
.redirect {gap:4px;padding-right:6px}
.redirect code {display:block;user-select:all;border:none;background:none;padding:0;color:var(--ink)}
.redirect button {width:44px}
[role=status]:empty,.between:empty {display:none}
</style>
