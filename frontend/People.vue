<script setup lang="ts">
import {card,closeCard,protect,showCard} from './navigation'
import {computed,nextTick,ref,watch} from 'vue'
import {api,bootstrap,changes,defaultZoneLabel,icon,notice,state,timezones,toast,type Go,type Invitation as Pending,type Person} from './model'
import {useData} from './useData'
import {extension} from './extension'
import ApiKeys from './ApiKeys.vue'
import Icon from './Icon.vue'
import IconGallery from './IconGallery.vue'
import Invitation from './Invitation.vue'
import Modal from './Modal.vue'
import Notice from './Notice.vue'
import Picker from './Picker.vue'
import TwoFactor from './TwoFactor.vue'

const p=defineProps<{go:Go;self?:boolean;back?:()=>void}>()
const emit=defineEmits<{close:[]}>()
const viewer=computed(()=>state.value!.viewer)
const people=ref<Person[]>([]), pending=ref<Pending[]>([])
const transfer=ref<{holder:string}>()
const {data:counts,error:countError}=useData('peopleTotals',()=>people.value.length?{}:null)
function total(person:Person,field:'totals'|'edits'='totals'){
  const totals=counts.value?.[field]
  if(totals)return Object.hasOwn(totals,person.id)?totals[person.id]:0
}
const selected=ref<Person>(), inviting=ref(false), target=ref<Person>(), canInviteUser=ref(false)
const creatingService=ref(false), serviceName=ref(''), serviceZone=ref(''), resetting=ref(false)
const busy=ref(false), name=ref(''), avatar=ref(''), error=ref(''), confirm=ref<'leave'|'member'|'admin'>()
const listError=ref(''), loading=ref(true)
const mine=computed(()=>selected.value?.id===viewer.value.member)
const edits=computed(()=>selected.value&&total(selected.value,'edits'))
const holder=computed(()=>!!transfer.value && transfer.value.holder===selected.value?.id)
const editable=computed(()=>viewer.value.admin||mine.value)
const zoneChanged=computed(()=>selected.value?.service&&serviceZone.value!==(selected.value.timezone||''))
const dirty=computed(()=>!!selected.value && (name.value!==selected.value.name||avatar.value!==(selected.value.icon||'')||zoneChanged.value))
const onlyAdmin=computed(()=>selected.value?.admin&&people.value.filter(o=>o.admin).length===1)
const invitation=computed(()=>pending.value.find(i=>i.target===selected.value?.id))
const assignedName=(person:Person)=>people.value.find(o=>o.id===person.assigned_to)?.name
const status=(person:Person)=>person.assigned_to?'Привязан к «'+assignedName(person)+'»':
  person.service?(person.active?'Сервисный аккаунт':'Сервисный аккаунт · Без доступа'):
  person.id===transfer.value?.holder?'Владелец бюджета · Администратор':
  person.admin?'Администратор':person.active?'Участник':person.linked?'Бывший участник':'Из импорта · Без доступа'
const isFormer=(person:Person)=>!person.active && person.linked && !person.service
const groups=computed(()=>{
  const active:Person[]=[], inactive:Person[]=[], former:Person[]=[]
  for(const person of people.value){
    if(person.assigned_to)continue
    if(person.active)active.push(person)
    else if(isFormer(person)&&total(person)===0)former.push(person)
    else inactive.push(person)
  }
  return [
    {title:'С доступом',members:active},
    {title:'Без доступа',members:inactive,imports:inactive.some(o=>!o.linked)},
    {title:'Бывшие без операций',members:former,collapsed:true}
  ].filter(group=>group.members.length)
})
const aliases=computed(()=>people.value.filter(o=>o.assigned_to===selected.value?.id))
const candidates=computed(()=>people.value.filter(o=>o.active && o.id!==selected.value?.assigned_to && o.id!==viewer.value.member)
  .map(o=>({id:o.id,name:o.name,icon:o.icon||undefined})))
const assignment=ref<Person|null>(), assignmentTitle=ref<HTMLElement>()
function chooseAuthor(id:string|null){
  assignment.value=id===null?null:people.value.find(o=>o.active && o.id===id)
  error.value=''
  nextTick(()=>assignmentTitle.value?.focus())
}
const until=(date:number)=>new Date(date*1000).toLocaleString('ru')
const action=computed(()=>confirm.value==='admin'?'Сделать администратором':confirm.value==='member'?'Снять права администратора':
  mine.value?'Покинуть бюджет':'Закрыть доступ к бюджету')
protect(()=>busy.value,()=>!!dirty.value||!!serviceName.value)
watch(()=>card.value.member,id=>{
  if(p.self)return
  const person=people.value.find(o=>o.id===id)
  if(person)edit(person)
  else selected.value=undefined
})
function edit(person:Person){
  if(!p.self&&card.value.member!==person.id)showCard({settings:'people',member:person.id},!!card.value.member)
  selected.value=person;name.value=person.name;avatar.value=person.icon||''
  serviceZone.value=person.timezone||''
  confirm.value=undefined;assignment.value=undefined;error.value='';resetting.value=false
}
function close(){
  selected.value=undefined
  if(p.self)emit('close')
  else closeCard({settings:'people'})
}
async function refresh(){
  loading.value=true;listError.value=''
  try{
    const result=await api('people')
    transfer.value=extension?.transfer?result.transfer:undefined
    people.value=result.people;pending.value=result.invitations;canInviteUser.value=result.canInviteUser
    if(!p.self&&card.value.member&&!selected.value){
      const person=people.value.find(o=>o.id===card.value.member)
      if(person)edit(person)
      else listError.value='Участник из ссылки недоступен.'
    }
    if(p.self && !selected.value){
      const me=people.value.find(o=>o.id===viewer.value.member)
      if(me)edit(me)
    }
  }catch(e){listError.value=(e as Error).message}
  finally{loading.value=false}
}
void refresh()
function invite(person?:Person){
  target.value=person;inviting.value=true
}
async function createService(){
  if(busy.value)return
  busy.value=true;error.value=''
  try{
    const {id}=await api('createServiceAccount',{name:serviceName.value,timezone:serviceZone.value||null})
    await refresh()
    creatingService.value=false
    const person=people.value.find(o=>o.id===id)
    if(person)edit(person)
    await bootstrap();changes.value++
  }catch(e){error.value=(e as Error).message}
  finally{busy.value=false}
}
async function revoke(id:string){
  if(busy.value)return
  busy.value=true
  error.value=''
  try{await api('revoke',{id});await refresh()}
  catch(e){
    if(selected.value)error.value=(e as Error).message
    else listError.value=(e as Error).message
  }
  finally{busy.value=false}
}
async function apply(){
  const person=selected.value
  if(busy.value||!person)return
  busy.value=true;error.value=''
  try{
    if(assignment.value!==undefined){
      if(!viewer.value.admin||person.active||person.linked||dirty.value||invitation.value)return
      await api('assignAuthor',{target:person.id,memberId:assignment.value?.id??null,
        previous:{assigned_to:person.assigned_to,name:person.name,memberName:assignment.value?.name??null}})
    }else if(confirm.value){
      await api('access',{target:person.id,role:confirm.value,previous:person.name,wasAdmin:person.admin})
      if(mine.value&&confirm.value==='leave'){location.replace('/');return}
    }else{
      await api('profile',{target:person.id,name:name.value,icon:avatar.value||null,
        ...(zoneChanged.value?{timezone:serviceZone.value||null}:{}),
        previous:{name:person.name,icon:person.icon,active:person.active,timezone:person.timezone}})
    }
    await bootstrap();changes.value++
    if(!p.self)await refresh()
    toast(assignment.value?'Профиль привязан':assignment.value===null?'Привязка отменена':confirm.value?'Доступ изменён':'Профиль сохранён')
    close()
  }catch(e){error.value=(e as Error).message}
  finally{busy.value=false}
}
function entries(person:Person){
  p.go('journal',{author:person.id,from:'1900-01-01',to:'2100-12-31'})
}
</script>
<template>
  <Modal v-if="!self||!selected" :back="back" :title="self?'Мой профиль':viewer.admin?'Участники и приглашения':'Участники'" :busy="busy" @close="emit('close')">
    <div class="between">
      <strong class="inline mint"><Icon name="wallet"/>{{state?.book.name}}</strong>
      <button class="link" @click="refresh" :disabled="busy||loading">Обновить</button>
    </div>
    <component v-if="transfer && !selected" :is="extension.transfer" :info="transfer" :people="people"
      v-model:busy="busy" :refresh="refresh"/>
    <template v-if="viewer.admin&&!self">
      <button class="primary" @click="invite()"><Icon name="add"/>Пригласить участника</button>
      <button class="soft" @click="serviceName='';serviceZone='';error='';creatingService=true"><Icon name="key"/>Создать сервисный аккаунт</button>
    </template>
    <small v-if="notice" role="status" class="mint">{{notice}}</small>
    <Notice :error="listError||countError"/>
    <small v-if="loading" role="status">Загружаю участников…</small>
    <template v-if="pending.length && viewer.admin">
      <h3>Действующие ссылки</h3>
      <div class="people-list">
        <div class="between identity" v-for="link in pending" :key="link.id">
          <span><strong>{{link.name||'Новый участник'}}</strong><small>До {{until(link.expires)}}</small>
            <small v-if="!link.canRegister">Только с существующим аккаунтом</small>
          </span>
          <button class="link negative" :disabled="busy" @click="revoke(link.id)">Отозвать</button>
        </div>
      </div>
    </template>
    <component v-for="{title,members,imports,collapsed} in groups" :key="title"
      :is="collapsed?'details':'section'" :class="collapsed?'rules':'stack'">
      <summary v-if="collapsed">{{title}} · {{members.length}}</summary>
      <h3 v-else>{{title}}</h3>
      <small v-if="imports && viewer.admin">Открой профиль из импорта, чтобы проверить операции, связать его с участником или пригласить человека.</small>
      <div class="people-list">
        <button class="between identity" v-for="person in members" :key="person.id" @click="edit(person)">
          <img v-if="person.icon" class="avatar" :src="icon(person.icon)" alt="">
          <span class="avatar" v-else aria-hidden="true">{{Array.from(person.name)[0]?.toUpperCase()}}</span>
          <span><strong>{{person.name}}{{person.id===viewer.member?' · Я':''}}</strong>
            <small>{{status(person)}}<template v-if="!countError"> · Операций {{total(person)??'…'}}</template></small>
          </span>
          <Icon name="next" :size="15"/>
        </button>
      </div>
    </component>
  </Modal>
  <Modal v-if="creatingService&&viewer.admin" title="Новый сервисный аккаунт" :busy="busy" @close="creatingService=false">
    <form class="stack" method="post" action="/api/createServiceAccount" @submit.prevent="createService">
      <label class="field">Имя сервисного аккаунта
        <input v-model.trim="serviceName" name="service" required autofocus autocomplete="off" maxlength="80" pattern=".*\S.*" placeholder="Например, Бот для чеков" :disabled="busy">
      </label>
      <div class="field">Часовой пояс
        <Picker v-model="serviceZone" label="Часовой пояс" :options="timezones" :empty="defaultZoneLabel('UTC')" glyph="time" :disabled="busy"/>
      </div>
      <small>Аккаунт для бота или скрипта в бюджете «{{state?.book.name}}». Входа по паролю нет. API-ключи можно создать в карточке аккаунта.</small>
      <Notice :error="error"/>
      <button type="submit" class="primary" :disabled="busy">Создать аккаунт</button>
    </form>
  </Modal>
  <Modal v-if="selected" :back="self?back:undefined" :key="selected.id" :title="mine?'Мой профиль':selected.name" :busy="busy" @close="close">
    <small>{{state?.book.name}} · {{status(selected)}}</small>
    <TwoFactor v-if="resetting && viewer.admin" :person="selected" v-model:busy="busy" @cancel="resetting=false"
      @done="close();refresh();toast('Одноразовые коды участника отключены')"/>
    <template v-else-if="assignment!==undefined && viewer.admin">
      <h3 ref="assignmentTitle" tabindex="-1">{{assignment?'Привязать профиль?':'Отвязать профиль?'}}</h3>
      <p v-if="assignment">В операциях профиля «{{selected.name}}» будут видны имя и аватар участника «{{assignment.name}}».</p>
      <p v-else>Вместо имени и аватара участника «{{assignedName(selected)}}» в операциях снова будет виден профиль «{{selected.name}}».</p>
      <strong v-if="!countError">Операций · {{total(selected)?.toLocaleString('ru')??'…'}}</strong>
      <small>Исходный автор и подписи в истории правок сохранятся. Права доступа не изменятся.</small>
      <div class="flex wrap">
        <button class="soft" :disabled="busy" @click="assignment=undefined;error=''">Отмена</button>
        <button class="primary" :disabled="busy" @click="apply">{{assignment?'Привязать профиль':'Отвязать профиль'}}</button>
      </div>
    </template>
    <template v-else-if="confirm">
      <h3>{{action}}?</h3>
      <p v-if="confirm==='leave' && selected.service">Все ключи аккаунта «{{selected.name}}» перестанут работать. История сохранится. Для нового подключения придётся создать другой сервисный аккаунт.</p>
      <p v-else-if="confirm==='leave'">
        {{mine?'Вы потеряете':selected.name+' потеряет'}} доступ к этому бюджету.
        {{mine?'Ваши API-ключи':'API-ключи участника'}} для этого бюджета будут отозваны.
        Операции и история правок останутся. Для возвращения будет достаточно нового приглашения.
      </p>
      <p v-else-if="confirm==='admin'">{{selected.name}} сможет управлять участниками, приглашать новых, менять общие настройки, выгружать и полностью удалять данные этого бюджета.</p>
      <p v-else>Участник «{{selected.name}}» сохранит доступ ко всем операциям. Его действующие приглашения будут отозваны.</p>
      <div class="flex wrap">
        <button class="soft" :disabled="busy" @click="confirm=undefined;error=''">Отмена</button>
        <button :class="confirm==='admin'?'primary':'danger'" :disabled="busy" @click="apply">{{action}}</button>
      </div>
    </template>
    <template v-else>
      <template v-if="editable">
        <div class="profile-editor">
          <IconGallery avatar v-model="avatar" :disabled="busy"/>
          <form id="profile-form" class="field" method="post" @submit.prevent="apply">
            <label for="profile-name">Имя в этом бюджете</label>
            <input id="profile-name" name="profile" v-model="name" maxlength="80" required :autocomplete="mine?'nickname':'off'">
          </form>
        </div>
        <div v-if="selected.service&&selected.active&&viewer.admin" class="field">Часовой пояс
          <Picker v-model="serviceZone" label="Часовой пояс" :options="timezones" :empty="defaultZoneLabel('UTC')" glyph="time" :disabled="busy"/>
          <small>Действует для всех ключей этого аккаунта в API и MCP. Время прежних операций сохранится.</small>
        </div>
        <small v-if="!isFormer(selected)">Изменения видны только в этом бюджете. Подписи в истории правок сохраняются.</small>
        <button type="submit" form="profile-form" class="primary" :disabled="busy||!dirty">Сохранить профиль</button>
      </template>
      <small v-if="isFormer(selected)">
        Удалить профиль нельзя. Он закреплён за прежним аккаунтом, чтобы участник мог вернуться со своими настройками.
        <template v-if="edits">Записей от его имени в истории правок — {{edits.toLocaleString('ru')}}.</template>
      </small>
      <button v-if="total(selected)!==0" class="soft" @click="entries(selected)">
        <Icon name="list"/>{{selected.assigned_to?'Операции исходного профиля':'Операции автора'}}<template v-if="counts"> · {{total(selected)}}</template>
      </button>
      <details v-if="viewer.admin && aliases.length" class="rules">
        <summary>Привязанные профили · {{aliases.length}}</summary>
        <div class="people-list">
          <small v-if="dirty && selected.active">Сначала сохрани изменения в профиле.</small>
          <button v-for="profile in aliases" :key="profile.id" class="between identity" :disabled="busy||dirty" @click="edit(profile)">
            <span><strong>{{profile.name}}</strong><small v-if="!countError">Операций {{total(profile)??'…'}}</small></span>
            <Icon name="next" :size="15"/>
          </button>
        </div>
      </details>
      <template v-if="viewer.admin&&!selected.active&&!selected.service">
        <template v-if="invitation">
          <small>Для профиля уже есть приглашение. Сначала отзови ссылку, чтобы {{selected.linked?'создать новую':'связать профиль с участником или создать новую'}}.</small>
          <button class="link negative" :disabled="busy" @click="revoke(invitation.id)">Отозвать приглашение</button>
        </template>
        <small v-else-if="dirty">Сначала сохрани изменения в профиле.</small>
        <template v-else>
          <small v-if="!selected.linked && aliases.length">Чтобы связать этот профиль с участником, сначала отвяжи от него остальные профили.</small>
          <div v-else-if="!selected.linked" class="profile-assignment">
            <h3>Автор операций</h3>
            <button v-if="selected.assigned_to!==viewer.member" class="soft" :disabled="busy" @click="chooseAuthor(viewer.member)">
              <Icon name="person"/>Это я
            </button>
            <Picker v-if="candidates.length" label="Связать с участником" placeholder="Выбрать участника" glyph="people"
              model-value="" :options="candidates" :disabled="busy" @pick="chooseAuthor"/>
            <button v-if="selected.assigned_to" class="soft" :disabled="busy" @click="chooseAuthor(null)">
              <Icon name="undo"/>Отменить привязку
            </button>
          </div>
          <button v-if="!selected.assigned_to" class="soft" :disabled="busy" @click="invite(selected)">
            <Icon name="add"/>Пригласить на этот профиль
          </button>
        </template>
      </template>
      <template v-if="selected.active">
        <ApiKeys v-if="editable&&!self" :person="selected"/>
        <button v-if="viewer.admin && selected.canResetOtp" class="soft" :disabled="busy||dirty" @click="resetting=true;error=''">
          <Icon name="shield"/>Сбросить одноразовые коды
        </button>
        <component v-if="transfer && selected.admin" :is="extension.transfer" :info="transfer" :people="people"
          :person="selected" :dirty="dirty" v-model:busy="busy" :refresh="refresh"/>
        <button v-if="viewer.admin&&!holder&&!onlyAdmin&&!selected.service" class="soft" :disabled="busy" @click="confirm=selected.admin?'member':'admin'">
          {{selected.admin?'Снять права администратора':'Сделать администратором'}}
        </button>
        <small v-if="!holder && onlyAdmin && mine">Перед выходом назначь другого администратора.</small>
        <button v-else-if="editable && !holder" class="link negative" :disabled="busy" @click="confirm='leave'">{{mine?'Покинуть бюджет':'Закрыть доступ к бюджету'}}</button>
      </template>
    </template>
    <Notice :error="error||listError"/>
  </Modal>
  <Invitation v-if="inviting" :target="target" :canInviteUser="canInviteUser" @close="inviting=false" @updated="refresh"/>
</template>
