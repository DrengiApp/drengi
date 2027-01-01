<script setup lang="ts">
import {computed,onUnmounted,ref,watch} from 'vue'
import {accounts,api,books,bookUrl,bootstrap,changes,items,requestKey,savePreferences,state,toast,type Filters,type Go} from './model'
import {activeLink,debtInvite,linked,linkError,linksReady,refreshLinks,requestSync,type DebtScope} from './debts'
import {destination,initial,useView} from './navigation'
import DebtSheet from './DebtSheet.vue'
import Icon from './Icon.vue'
import InvitationLink from './InvitationLink.vue'
import Modal from './Modal.vue'
import Notice from './Notice.vue'
import Picker from './Picker.vue'

const p=defineProps<{initial?:Partial<Filters>;go:Go}>()
const account=ref(p.initial?.account||'')
const code=ref(debtInvite.value),join=ref(!!code.value||p.initial?.account==='')
const scopes:Record<DebtScope,string>={
  balances:'Только остатки',history:'Остатки и движения',notes:'Остатки, движения и примечания'
}
const offered=ref<DebtScope>('history')
const consent=ref(false),create=ref(false),newName=ref('')
const busy=ref(false),error=ref(''),disconnect=ref(false)
const invitation=ref<{code:string;expires:number;id:string}>()
const debts=computed(()=>accounts.value.filter(a=>items.value[a.id]?.debt&&!a.hidden))
const eligible=computed(()=>debts.value.filter(a=>!linked.value[a.id]))
const selected=computed(()=>linked.value[account.value])
// Poll rapidly only while the user is watching this connection or confirmation.
let fastUntil=0
watch(selected,(link,previous,cleanup)=>{
  if(!link || !(link.busy||link.pendingMark||(!activeLink(link)&&!link.issue)))return
  if(link.id!==previous?.id || link.state!==previous.state || link.busy!==previous.busy || link.pendingMark!==previous.pendingMark)
    fastUntil=Date.now()+60000
  if(Date.now()>=fastUntil)return
  const timer=window.setTimeout(refreshLinks,2500)
  cleanup(()=>clearTimeout(timer))
},{immediate:true})
const seed=initial.value
useView(()=>account.value===p.initial?.account?seed:{filters:{account:account.value}})
const minutes=ref(0)
watch(()=>selected.value?.state==='invite'&&selected.value.expires,(expires,_,cleanup)=>{
  if(!expires)return
  const end=Date.parse(expires)
  let timer:number
  function tick(){
    const left=end-Date.now()
    minutes.value=Math.max(0,Math.ceil(left/60000))
    if(left>0)timer=window.setTimeout(tick,left%60000||60000)
  }
  tick()
  cleanup(()=>clearTimeout(timer))
},{immediate:true})
const lifetime=computed(()=>minutes.value===1?'меньше минуты':'ещё '+minutes.value+' мин')
const parsed=computed(()=>code.value.trim().match(/^(https?:\/\/[^/?#\s]+)\/#debt=link1-(history|notes|balances)-[0-9a-f]{64}$/))
const scope=computed(()=>join.value?parsed.value?.[2]:offered.value)
const withNotes=computed(()=>scope.value==='notes')
const admin=computed(()=>state.value?.viewer.admin)
const making=computed(()=>join.value&&(create.value||!eligible.value.length))
const choices=computed(()=>books.value.filter(b=>b.admin).map(b=>({id:b.book,name:b.name})))
const request=requestKey()
const ready=computed(()=>admin.value&&!busy.value&&(making.value?newName.value.trim():account.value)
  &&(!join.value||parsed.value&&(!withNotes.value||consent.value)))

watch(code,()=>{consent.value=false;error.value=''})
watch(account,()=>{error.value='';disconnect.value=false;invitation.value=undefined})
watch([linksReady,linked],()=>{
  if(!linksReady.value)return
  if(!account.value&&!join.value){
    const links=Object.values(linked.value)
    account.value=links.find(l=>l.equal===false)?.account||links[0]?.account||''
  }
  if(invitation.value&&selected.value?.state!=='invite')invitation.value=undefined
},{immediate:true})
onUnmounted(()=>debtInvite.value='')
function setMode(accept:boolean){
  join.value=accept
  consent.value=create.value=false
  error.value=''
}
async function chooseBook(book:string){
  if(book===state.value!.book.book)return
  await savePreferences()
  location.assign(bookUrl(book)+(debtInvite.value?new URL(debtInvite.value).hash:'#settlements'))
}
async function submit(){
  if(!ready.value)return
  error.value=''
  busy.value=true
  try{
    const params={action:join.value?'join':'invite',scope:scope.value,
      ...(join.value?{code:code.value.trim()}:{}),...(making.value?{newName:newName.value.trim()}:{account:account.value})}
    const result=await api('debtChange',making.value?request(params):params)
    if(making.value){await bootstrap();changes.value++}
    account.value=result.account
    if(result.code&&result.expires&&result.id){
      invitation.value={code:result.code,expires:Date.parse(result.expires)/1000,id:result.id}
    }
    code.value=debtInvite.value=newName.value=''
    setMode(false)
    await refreshLinks()
  }catch(e){error.value=(e as Error).message;await refreshLinks()}
  finally{busy.value=false}
}
async function cancel(){
  const link=selected.value
  if(!link||busy.value)return
  busy.value=true
  try{
    await api('debtChange',{action:'disconnect',link:link.id,account:link.account})
    invitation.value=undefined
    disconnect.value=false
    code.value=''
    error.value=''
    await refreshLinks()
    toast(activeLink(link)?'Связь разорвана':'Приглашение отменено')
  }catch(e){error.value=(e as Error).message;await refreshLinks()}
  finally{busy.value=false}
}
async function retry(){
  error.value=''
  try{await requestSync(selected.value)}catch(e){error.value=(e as Error).message}
}
</script>
<template>
  <section class="panel settlements">
    <div class="between section-title">
      <div class="inline">
        <h2>Взаиморасчёты</h2>
        <Picker v-if="selected" v-model="account" label="Долговой счёт" :options="debts" glyph="wallet" small/>
      </div>
      <a v-if="account&&items[account]" class="link muted" aria-label="Выписка" title="Выписка" v-bind="destination('statement',{account})">
        <Icon name="statement" :size="16"/><span>Выписка</span>
      </a>
    </div>
    <Notice :error="linkError"/>
    <button v-if="linkError" class="link" @click="refreshLinks">Обновить</button>
    <p v-if="!linksReady&&!linkError" class="muted">Загрузка…</p>
    <template v-if="linksReady">
      <Notice :error="error"/>
      <DebtSheet v-if="selected&&activeLink(selected)" :key="selected.id" :link="selected"
        :initial="account===p.initial?.account?p.initial:undefined" @disconnect="disconnect=true"/>
      <div v-else-if="selected" class="stack debt-setup">
        <template v-if="selected.state==='invite'">
          <p v-if="!minutes">Срок действия ссылки истёк.</p>
          <InvitationLink v-else-if="invitation&&invitation.id===selected.id" :invitation="invitation" @done="invitation=undefined">
            Одноразовая ссылка · {{lifetime}}
          </InvitationLink>
          <p v-else>Ссылка действует {{lifetime}}. Если потерялась, отзови её и создай новую.</p>
        </template>
        <template v-else>
          <p>{{selected.state==='join'?'Подключаем счёт':'Проверяем обратную связь'}} · {{selected.origin}}</p>
          <Notice :error="selected.issue||''"/>
          <button v-if="selected.issue" class="link" :disabled="selected.busy" @click="retry">Повторить</button>
        </template>
        <small>{{scopes[selected.scope]}}</small>
        <button class="link negative" :disabled="busy" @click="cancel">{{selected.state==='invite'?'Отозвать ссылку':'Отменить подключение'}}</button>
      </div>
      <div v-else-if="!admin" class="stack debt-setup">
        <p>Связать счета может администратор бюджета.</p>
        <Picker v-if="debtInvite&&choices.length" :options="choices" label="Бюджет" @pick="chooseBook"/>
      </div>
      <form v-else class="stack debt-setup" @submit.prevent="submit">
        <div class="segment flex wrap">
          <button type="button" :aria-pressed="!join" :disabled="busy" @click="setMode(false)">Создать ссылку</button>
          <button type="button" :aria-pressed="join" :disabled="busy" @click="setMode(true)">У меня есть ссылка</button>
        </div>
        <label class="field" v-if="join">Ссылка для взаиморасчётов
          <input v-model="code" autocomplete="off" spellcheck="false" maxlength="400" :disabled="busy" required>
          <small v-if="code.includes('/#debt=1-')" class="negative">Ссылка старого формата. Попроси новую после обновления.</small>
          <small v-else-if="code&&!parsed" class="negative">Вставь ссылку целиком</small>
          <small v-else-if="parsed">{{parsed[1]}}</small>
        </label>
        <div class="field" v-if="debtInvite&&choices.length>1">
          <span>Бюджет</span>
          <Picker :model-value="state!.book.book" label="Бюджет" :options="choices" @pick="chooseBook" :disabled="busy"/>
        </div>
        <div v-if="!making" class="field">
          <span>Долговой счёт</span>
          <Picker create="account" debt v-model="account" :options="join?eligible:debts" label="Долговой счёт" glyph="wallet" :disabled="busy"/>
        </div>
        <label v-else class="field">Новый долговой счёт
          <input v-model="newName" maxlength="64" :disabled="busy" autocomplete="off" required>
        </label>
        <button v-if="join&&eligible.length" class="link" type="button" :disabled="busy" @click="create=!create">
          {{create?'Выбрать существующий счёт':'Создать новый счёт'}}
        </button>
        <fieldset v-if="!join" class="radio-options" aria-label="Что показывать друг другу" :disabled="busy">
          <label v-for="(label,value) in scopes" :key="value">
            <input type="radio" name="debtScope" v-model="offered" :value="value">{{label}}
          </label>
        </fieldset>
        <p v-if="scope==='balances'">Участники обоих бюджетов увидят только текущие остатки по валютам и время расчёта. Без движений, примечаний и подтверждений.</p>
        <template v-else-if="scope">
          <p>Участники обоих бюджетов увидят начальные остатки, все движения с точным временем, валютой и суммой, а также старые и новые подтверждения.</p>
          <small>Названия счетов, статьи, теги, авторы и чеки останутся в своём бюджете.</small>
        </template>
        <div v-if="withNotes" class="stack debt-consent">
          <strong>Откроется полный текст примечаний.</strong>
          <label v-if="join" class="inline"><input type="checkbox" v-model="consent" required :disabled="busy">Согласен на обмен примечаниями</label>
        </div>
        <small v-else-if="join&&scope==='history'">Без примечаний</small>
        <button class="primary" :disabled="!ready">{{join?(making?'Создать и связать':'Связать счета'):'Получить ссылку'}}</button>
      </form>
    </template>
    <Modal v-if="disconnect&&selected" title="Разорвать связь?" :busy="busy" @close="disconnect=false">
      <div class="stack">
        <p>Встречные данные исчезнут. Другой сервер узнает о разрыве при следующем обмене. Уже сохранённые копии могут остаться.</p>
        <p>Свои записи и подтверждения останутся у счёта «{{items[account]?.name}}». При новой связи с историей их увидит другая сторона.</p>
        <Notice :error="error"/>
        <div class="between">
          <button class="soft" :disabled="busy" @click="disconnect=false">Отмена</button>
          <button class="danger" :disabled="busy" @click="cancel">Разорвать связь</button>
        </div>
      </div>
    </Modal>
  </section>
</template>
