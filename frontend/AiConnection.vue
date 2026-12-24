<script setup lang="ts">
import {ref,useId} from 'vue'
import {api,Failure,state,type AiConfig,type Reply} from './model'
import Notice from './Notice.vue'
import Reauthenticate from './Reauthenticate.vue'

const props=defineProps<{initial:AiConfig;installation?:boolean}>()
const emit=defineEmits<{expired:[];saved:[config:AiConfig&Reply]}>()
const busy=defineModel<boolean>('busy',{required:true})
const id=useId(),config=ref(props.initial),form=ref({...props.initial}),token=ref('')
const reauth=ref<{passwordOnly:boolean}>(),error=ref(''),saved=ref(false)
if(props.installation)form.value.own=true
else if(!config.value.own){
  form.value.own=true
  changeKey()
}
function changeKey(){
  token.value=''
  const f=form.value,initial=config.value
  f.telegram=f.own===initial.own && initial.telegram
  f.receipts=f.own===initial.own && initial.receipts
  f.receiptItems=f.own===initial.own && initial.receiptItems
}
async function save(){
  if(busy.value)return
  reauth.value=undefined
  busy.value=true
  error.value=''
  saved.value=false
  try{
    const data=await api(props.installation?'saveInstallationAi':'saveBudgetAi',{...form.value,token:token.value.trim()})
    token.value=''
    config.value=data
    form.value={...data,own:!!props.installation||data.own}
    emit('saved',data)
    saved.value=true
  }catch(e){
    if(e instanceof Failure && e.status===403 && props.installation)emit('expired')
    else if(e instanceof Failure && e.extras.step==='reauth')reauth.value={passwordOnly:!!e.extras.passwordOnly}
    else error.value=(e as Error).message
  }finally{busy.value=false}
}
</script>

<template>
  <form class="stack" method="post" autocomplete="off" @submit.prevent="save" @input="saved=false;error=''">
    <small v-if="installation">Общий ключ доступен для всех бюджетов установки. Запросы оплачивает владелец ключа. У бюджета может быть своё подключение.</small>
    <template v-else>
      <small v-if="config.shared">Свой ключ заменяет подключение установки для всех задач бюджета «{{state?.book.name}}». Сними галочку, чтобы использовать общее подключение и настроить его разрешения.</small>
      <small v-else>Общего подключения нет. Здесь можно настроить нейросеть для бюджета «{{state?.book.name}}».</small>
      <label class="inline" :for="id+'own'">
        <input :id="id+'own'" v-model="form.own" name="own" type="checkbox" :disabled="busy" @change="changeKey">
        Использовать свой ключ API
      </label>
      <small v-if="!form.own && config.shared">Общее подключение · {{config.shared.base}}</small>
    </template>
    <template v-if="form.own">
      <label class="field" :for="id+'base'">Базовый адрес API
        <input :id="id+'base'" v-model.trim="form.base" type="url" name="base" required maxlength="240" :disabled="busy"
          :aria-describedby="id+'hint'" autocapitalize="off" spellcheck="false">
      </label>
      <small :id="id+'hint'">OpenAI или совместимый сервис. Укажи публичный адрес HTTPS без ключа. Проверь, кому доверяешь данные и ключ.</small>
      <label class="field" :for="id+'key'">Ключ API
        <input :id="id+'key'" v-model="token" type="password" name="token" autocomplete="off"
          data-1p-ignore data-bwignore="true" data-lpignore="true" data-protonpass-ignore="true" data-form-type="other"
          maxlength="1024" :disabled="busy"
          :required="!config.own||config.base!==form.base" :placeholder="config.own && config.base===form.base?'Пусто — оставить сохранённый ключ':''">
      </label>
      <label class="field" :for="id+'model'">Модель для текста
        <input :id="id+'model'" v-model.trim="form.model" name="model" required maxlength="128" :disabled="busy" autocapitalize="off" spellcheck="false">
      </label>
      <label class="field" :for="id+'voice'">Модель для речи
        <input :id="id+'voice'" v-model.trim="form.voice" name="voice" required maxlength="128" :disabled="busy" autocapitalize="off" spellcheck="false">
      </label>
    </template>
    <template v-if="form.own||!installation">
      <label class="inline" :for="id+'telegram'">
        <input :id="id+'telegram'" v-model="form.telegram" name="telegram" type="checkbox" :disabled="busy">
        Использовать для Telegram
      </label>
      <small v-if="!form.own && config.shared && !config.shared.telegram">Владелец отключил Telegram для общего ключа.</small>
      <label class="inline" :for="id+'receipts'">
        <input :id="id+'receipts'" v-model="form.receipts" name="receipts" type="checkbox" :disabled="busy">
        Использовать для распознавания чеков по изображениям
      </label>
      <small v-if="!form.own && config.shared && !config.shared.receipts">Владелец отключил распознавание чеков для общего ключа.</small>
      <small>Если QR не дал состав покупки, сервис получит снимки или страницы PDF. Для этого нужна модель с поддержкой изображений.</small>
      <label class="inline" :for="id+'receipt-items'">
        <input :id="id+'receipt-items'" v-model="form.receiptItems" name="receiptItems" type="checkbox" :disabled="busy">
        Использовать для разбора содержимого чеков
      </label>
      <small v-if="!form.own && config.shared && !config.shared.receiptItems">Владелец отключил разбор содержимого для общего ключа.</small>
      <small>Сервис сможет читать текст чека, получать названия товаров, категории и похожие примеры из этого бюджета. Для текста и голоса из Telegram нужно также согласие участника в «Предпочтениях».</small>
    </template>
    <label v-if="installation && config.own" class="inline" :for="id+'remove'">
      <input :id="id+'remove'" v-model="form.own" :true-value="false" :false-value="true" name="remove" type="checkbox" :disabled="busy" @change="changeKey">
      Удалить общее подключение
    </label>
    <small v-if="config.own && !form.own" class="warn">После сохранения {{installation?'общий ключ':'ключ бюджета'}} будет удалён.</small>
    <small v-if="saved" class="mint" role="status">Настройки нейросети сохранены</small>
    <button class="primary" type="submit" :disabled="busy">{{installation && !form.own?'Удалить подключение':'Сохранить'}}</button>
  </form>
  <Notice :error="error"/>
  <Reauthenticate v-if="reauth" app-only :password-only="reauth.passwordOnly" @verified="save" @cancel="reauth=undefined">
    Подтверди изменение настроек нейросети в бюджете «{{state?.book.name}}».
  </Reauthenticate>
</template>

<style scoped>
form {gap:10px;overflow-wrap:anywhere}
.inline {min-height:48px}
</style>
