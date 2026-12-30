<script setup lang="ts">
import {computed,nextTick,onMounted,ref,shallowRef,useId} from 'vue'
import {api,exportJob,Failure,iso,locked,replaced,saveDownload,state,timezones,zone,type ArchivePreview} from './model'
import Picker from './Picker.vue'
import Icon from './Icon.vue'
import Modal from './Modal.vue'
import Notice from './Notice.vue'
import TransactionImport from './TransactionImport.vue'
import ImportMentions from './ImportMentions.vue'
import type {TagMode} from './model'
import ReceiptStorage from './ReceiptStorage.vue'
import BookId from './BookId.vue'

defineProps<{toSettings:()=>void}>()
defineEmits<{close:[]}>()
const id=useId()
const sourceZone=ref(zone.value), external=ref(false)
const append=ref(false)
const operationsFile=shallowRef<File>()
const input=ref<HTMLInputElement>(), title=ref<HTMLElement>(), undo=ref<HTMLButtonElement>()
const preview=shallowRef<ArchivePreview & {file:File|null}>()
const destination=ref<'new'|'replace'>('new'), name=ref(''), bookId=ref(''), profile=ref('')
const selfAuthor=ref(''), idError=ref('')
const authors=computed(()=>preview.value?.authors.filter(a=>destination.value==='new'||a.canReplace)??[])
const confirmed=ref(false), converted=ref(false), pending=ref(''), error=ref('')
const media=shallowRef<Awaited<ReturnType<typeof api<'receiptBatches'>>>>()
const originals=ref(true), restored=ref<number>()
const storage=ref(false)
async function batches(){
  try{
    media.value=await api('receiptBatches')
    originals.value=media.value.fits
    exportJob.value=media.value.transfer
  }catch(e){error.value=(e as Error).message}
}
onMounted(()=>{if(state.value?.viewer.admin)batches()})
const stamp=(time:number)=>new Date(time*1000).toLocaleString('ru',{dateStyle:'short',timeStyle:'short',timeZone:zone.value})
async function prepare(){
  pending.value='Заказываю полный архив…'
  error.value=''
  try{exportJob.value=(await api('prepareExport',{replace:exportJob.value?.id})).transfer}
  catch(e){error.value=(e as Error).message}
  finally{pending.value=''}
}
async function receiptFiles(token:string, input?:HTMLInputElement){
  if(pending.value)return
  const files=Array.from(input?.files||[])
  if(!token&&!files.length)return
  pending.value=token?'Собираю архив чеков…':'Проверяю оригиналы…'
  restored.value=undefined;error.value=''
  try{
    if(token)saveDownload(await api('exportReceiptFiles',{token}))
    else {
      restored.value=0
      for(const file of files){
        const body=new FormData()
        body.set('file',file)
        const result=await api('restoreReceiptFiles',body)
        restored.value+=result.added
      }
    }
  }catch(e){error.value=(e as Error).message}
  finally{
    if(input)input.value=''
    if(!token||error.value)await batches()
    pending.value=''
  }
}
const rows={name:'Название',operations:'Операции',entries:'Проводки',openings:'Начальные остатки',
  accounts:'Счета',assets:'Валюты',users:'Профили',icons:'Значки',linkedIcons:'Привязки значков',
  history:'Записи истории',from:'Первая дата',to:'Последняя дата'}
function value(counts:ArchivePreview['before'],key:keyof typeof rows){
  const v=counts[key]
  if(typeof v==='number')return v.toLocaleString('ru')
  if(!v)return '—'
  if(key==='name')return v
  return iso(v)
}
async function download(file?:File,transactions=false){
  if(pending.value||(file&&!preview.value?.canConvert))return
  confirmed.value=false;converted.value=false
  pending.value=file?'Преобразую выгрузку…':'Готовлю файл…';error.value=''
  try{
    const body=new FormData()
    if(file){body.set('file',file);body.set('sourceZone',sourceZone.value);body.set('tagMode',preview.value!.tagMode)}
    const result=file?await api('convert',body):await api('export',{transactions,originals:originals.value})
    if(locked.value||replaced.value)return
    saveDownload(result)
    converted.value=!!file
  }catch(e){error.value=(e as Error).message}
  finally{pending.value=''}
}
function back(){
  const target=preview.value?.file?input:undo
  preview.value=undefined;confirmed.value=false;converted.value=false;error.value=''
  nextTick(()=>target.value?.focus())
}
function check(){
  const file=input.value?.files?.[0]
  if(!file)return
  if(!file.size||file.size>64*1024*1024){
    error.value='Выбери непустой файл .drengi или ZIP размером до 64 МиБ.'
    input.value?.focus()
    return
  }
  if(/\.(csv|tsv|txt|xlsx|ods)$/i.test(file.name)){
    operationsFile.value=file
    append.value=true
  }else transfer(file)
}
async function transfer(file:File|null,review?:ArchivePreview,tagMode:TagMode=review?.tagMode||'link'){
  const create=!!file && destination.value==='new' && !!review
  const confirm=create?review?.createConfirm:review?.confirm
  if(pending.value || (review && (!confirm || (create ? review.createError : !confirmed.value || review.replaceError))))return
  confirmed.value=false
  pending.value=create?'Создаю бюджет…':confirm?'Заменяю данные…':file?'Проверяю файл…':'Проверяю копию…'
  error.value=idError.value=''
  try{
    const body=new FormData()
    if(file){body.set('file',file);body.set('sourceZone',sourceZone.value);body.set('tagMode',tagMode)}
    else body.set('undo','1')
    if(create){
      body.set('destination','new')
      body.set('name',name.value.trim())
      body.set('bookId',bookId.value)
      body.set('profile',profile.value.trim())
    }
    if(confirm)body.set('confirm',confirm)
    if(file && confirm && selfAuthor.value)body.set('selfAuthor',selfAuthor.value)
    const result=await api('import',body)
    if(result.applied)return
    if(confirm||!result.confirm)throw new Failure('Проверь данные заново.')
    if(preview.value&&preview.value.file===file){
      converted.value=false
      preview.value={...result,file}
      return
    }
    destination.value=file && result.createConfirm?'new':'replace'
    bookId.value=''
    selfAuthor.value=''
    const suffix=result.after.name===result.before.name?' · Копия':''
    name.value=Array.from(result.after.name).slice(0,80-suffix.length).join('').trimEnd()+suffix
    profile.value=state.value?.viewer.name||''
    preview.value={...result,file}
    await nextTick()
    title.value?.focus()
  }catch(e){
    if(file&&!confirm&&e instanceof Failure&&e.extras.transactionsOnly){
      operationsFile.value=file
      append.value=true
      return
    }
    if(create && e instanceof Failure && e.extras.field==='bookId'){
      idError.value=e.message
      return
    }
    if(confirm)back()
    error.value=confirm && (!(e instanceof Failure)||e.status<400||e.status>=500)
      ?create?'Результат импорта неизвестен. Перезагрузи страницу и проверь список бюджетов.'
        :'Результат замены неизвестен. Перезагрузи страницу и проверь бюджет.'
      :(e as Error).message
  }finally{pending.value=''}
}
</script>

<template>
  <TransactionImport v-if="append||!state?.viewer.admin" :initial="preview?.file||operationsFile" :initial-zone="sourceZone" :initial-tag-mode="preview?.tagMode"
    @close="$emit('close')" @back="append=false;operationsFile=undefined" :to-settings="toSettings"/>
  <Modal v-else title="Импорт и экспорт" :back="!preview?toSettings:undefined" :wide="!!preview" :busy="!!pending" @close="$emit('close')">
    <div class="archive stack">
      <strong class="inline mint"><Icon name="wallet"/>{{state?.book.name}}</strong>
      <form v-show="!preview" class="stack" action="/api/import" method="post" enctype="multipart/form-data"
        aria-label="Загрузка бюджета" @submit.prevent="check">
        <div class="field">
          <button type="button" class="primary" :disabled="!!pending" @click="append=true"><Icon name="add"/>Добавить операции</button>
          <small>Выписка в CSV, XLSX, ODS или архив. Выбери строки, сопоставь счета и проверь дубли. Текущие данные сохранятся.</small>
        </div>
        <h3>Экспорт</h3>
        <div v-if="media&&(media.batches.length||exportJob)" class="field">
          <strong>Бюджет и оригиналы в одном ZIP</strong>
          <small>Архив соберётся в фоне. Можно закрыть окно. Для переноса распакуй ZIP, загрузи budget.drengi, затем выбери все части receipts в «Оригиналах чеков».</small>
          <p v-if="exportJob?.pending" role="status">Готовим архив · {{exportJob.progress}} %</p>
          <template v-else>
            <p v-if="exportJob?.issue" class="warn" role="alert">{{exportJob.issue}}</p>
            <template v-if="exportJob?.bytes">
              <a class="link" :href="'/api/exports/'+state.viewer.bookId+'/'+exportJob.id" download>
                <Icon name="download" :size="16"/>Скачать полный ZIP · {{(exportJob.bytes/1048576).toLocaleString('ru',{maximumFractionDigits:2})}} МиБ
              </a>
              <small>Запрошен {{stamp(exportJob.requested)}}. Доступен до {{stamp(exportJob.expires)}} · {{zone}}.</small>
            </template>
            <button type="button" class="soft" :disabled="!!pending" @click="prepare">
              {{exportJob?.bytes?'Заменить архив свежей копией':'Подготовить полный ZIP'}}
            </button>
          </template>
        </div>
        <div class="field">
          <button type="button" class="soft" :disabled="!!pending" @click="download()">
            <Icon name="download"/>Скачать бюджет .drengi
          </button>
          <small>Операции, история, участники, справочники, значки, чеки и правила. Файлы не зашифрованы и могут содержать чувствительную информацию.</small>
          <label v-if="media?.fits && media.batches.length" class="inline" :for="id+'-photos'">
            <input :id="id+'-photos'" type="checkbox" v-model="originals" name="photos" :disabled="!!pending">Включить оригиналы чеков
          </label>
          <p v-if="!originals" class="warn">В файл бюджета войдут описания чеков. Скачай все части архива оригиналов отдельно.</p>
          <p v-if="media?.missing" class="warn">Отсутствуют оригиналы ({{media.missing}}). Их можно восстановить из ZIP.</p>
          <button type="button" class="link" :disabled="!!pending" @click="download(undefined,true)">
            <Icon name="download" :size="16"/>Скачать только операции .drengi
          </button>
        </div>
        <details v-if="media && (media.batches.length||media.missing)">
          <summary>Оригиналы чеков</summary>
          <div class="field">
            <button type="button" class="link" v-for="(batch,i) in media.batches" :key="batch.id" :disabled="!!pending"
              @click="receiptFiles(batch.id)"><Icon name="download" :size="16"/>Скачать ZIP · часть {{i+1}} из {{media.batches.length}} · {{(batch.bytes/1048576).toLocaleString('ru',{maximumFractionDigits:2})}} МиБ</button>
            <small>Скачанные файлы останутся в бюджете. После переноса бюджета можно восстановить недостающие оригиналы из одного или нескольких ZIP.</small>
            <button type="button" class="soft" v-if="media.batches.length" :disabled="!!pending"
              @click="storage=true;restored=undefined">Выгрузить за период</button>
            <label :for="id+'-restore'">Восстановить оригиналы из ZIP</label>
            <input :id="id+'-restore'" name="originals" type="file" accept=".zip,application/zip" multiple :disabled="!!pending"
              @change="receiptFiles('', $event.target as HTMLInputElement)">
            <small v-if="restored!==undefined" role="status">Восстановлено файлов — {{restored}}.</small>
          </div>
        </details>
        <h3>Бюджет целиком</h3>
        <div class="field">
          <label :for="id">Файл .drengi или ZIP</label>
          <small :id="id+'-help'">До 64 МиБ. Подойдут резервная копия в формате импорта, расширенный снимок или старый ZIP Drengi.</small>
          <input ref="input" :id="id" type="file" name="file" required accept=".drengi,.zip,application/zip"
            :aria-describedby="id+'-help'" :disabled="!!pending" @change="error='';external=!!input?.files?.[0]&&!/\.drengi$/i.test(input.files[0].name)">
        </div>
        <div class="field" v-if="external">
          <span>Часовой пояс для записей без смещения</span>
          <Picker v-model="sourceZone" :options="timezones" label="Часовой пояс импорта" glyph="time" :disabled="!!pending"/>
        </div>
        <div class="field">
          <button type="submit" class="soft" :disabled="!!pending"><Icon name="upload"/>Проверить файл</button>
          <small>Проверка не меняет бюджет. На следующем шаге выбери, как использовать данные файла.</small>
        </div>
        <button v-if="state?.book.can_undo===true" ref="undo" class="soft" type="button" :disabled="!!pending" @click="transfer(null)">
          <Icon name="undo"/>Вернуть предыдущую копию
        </button>
      </form>
      <form v-if="preview" class="stack" action="/api/import" method="post" :aria-labelledby="id+'-review'"
        @submit.prevent="transfer(preview.file,preview)">
        <h3 ref="title" :id="id+'-review'" tabindex="-1">Предпросмотр</h3>
        <ImportMentions v-if="preview.canConvert" :plan="preview" :pending="!!pending" :model-value="preview.tagMode"
          @update:model-value="transfer(preview!.file,undefined,$event)"/>
        <button type="button" v-if="preview.file" class="soft" :disabled="!!pending" @click="append=true">
          <Icon name="add"/>Взять только операции
        </button>
        <div v-if="preview.canConvert && preview.file" class="field">
          <button type="button" class="primary" :disabled="!!pending" @click="download(preview.file)">
            <Icon name="download"/>Скачать .drengi без замены
          </button>
          <small v-if="converted" class="mint" role="status">Файл передан браузеру. Данные бюджета не изменились.</small>
          <small v-else>В файл попадут данные из выбранной выгрузки. Текущий бюджет останется без изменений.</small>
          <Notice :error="error"/>
        </div>
        <table>
          <caption>{{preview.format}}<small v-if="preview.file"> · {{preview.file.name}}</small></caption>
          <thead><tr><th scope="col">Данные</th><th scope="col">Сейчас</th><th scope="col">{{preview.file?'В файле':'В копии'}}</th></tr></thead>
          <tbody>
            <tr v-for="(name,key) in rows" :key="key">
              <th scope="row">{{name}}</th>
              <td>{{value(preview.before,key)}}</td>
              <td>{{value(preview.after,key)}}</td>
            </tr>
          </tbody>
        </table>
        <ul v-if="preview.warnings.length">
          <li v-for="warning in preview.warnings" :key="warning">{{warning}}</li>
        </ul>
        <fieldset v-if="preview.file && preview.createConfirm" class="flex wrap" :disabled="!!pending" @change="confirmed=false;selfAuthor=''">
          <legend><strong>Куда импортировать</strong></legend>
          <label class="inline" :for="id+'-new'">
            <input :id="id+'-new'" type="radio" name="destination" value="new" v-model="destination">
            Создать новый бюджет
          </label>
          <label class="inline" :for="id+'-replace'">
            <input :id="id+'-replace'" type="radio" name="destination" value="replace" v-model="destination">
            Заменить текущий бюджет
          </label>
        </fieldset>
        <small v-else-if="preview.file">Чтобы импортировать файл в новый бюджет, попроси владельца установки разрешить создание бюджетов.</small>
        <div v-if="preview.file && authors.length" class="field">
          <label :for="id+'-author'">Кто из них я?</label>
          <select :id="id+'-author'" name="selfAuthor" v-model="selfAuthor" :disabled="!!pending"
            :aria-describedby="id+'-author-help'" @change="confirmed=false">
            <option value="">Выбрать позже</option>
            <option v-for="author in authors" :key="author.id" :value="author.id">{{author.name}} · операций {{author.total.toLocaleString('ru')}}</option>
          </select>
          <small :id="id+'-author-help'">В операциях выбранного профиля будет твоё имя.<template v-if="authors.find(a=>a.id===selfAuthor)?.grouped"> Это касается и всех авторов, уже связанных с ним в файле.</template> Остальные профили можно связать с участниками после импорта.</small>
        </div>
        <Notice v-if="destination==='new' && preview.createError" :error="preview.createError"/>
        <template v-else-if="destination==='new'">
          <p>Доступ к новому бюджету будет только у тебя. Данные, участники и приглашения текущего бюджета не изменятся.</p>
          <label class="field" :for="id+'-name'">Название нового бюджета
            <input :id="id+'-name'" name="name" v-model="name" autocomplete="off" required maxlength="80" pattern=".*\S.*" :disabled="!!pending">
          </label>
          <BookId v-model="bookId" :busy="!!pending" @update:model-value="idError=''"/>
          <Notice :error="idError"/>
          <label class="field" :for="id+'-profile'">Моё имя в новом бюджете
            <input :id="id+'-profile'" name="profile" v-model="profile" autocomplete="nickname" required maxlength="80" pattern=".*\S.*" :disabled="!!pending">
          </label>
        </template>
        <template v-else>
          <h3>Заменить данные бюджета «{{state?.book.name}}»</h3>
          <Notice v-if="preview.replaceError" :error="preview.replaceError"/>
          <ul>
            <li v-for="warning in preview.replacementWarnings" :key="warning">{{warning}}</li>
            <li>Текущие участники сохранят доступ, имена, аватары и личные настройки.</li>
          </ul>
          <p :id="id+'-impact'">Заменятся операции, справочники, сверки и история правок. Для отмены останется одна предыдущая версия. Несохранённые черновики пропадут.</p>
          <label class="inline" :for="id+'-confirm'">
            <input :id="id+'-confirm'" type="checkbox" name="confirmed" required v-model="confirmed"
              :disabled="!!pending||!!preview.replaceError" :aria-describedby="id+'-impact'">
            Подтверждаю замену всего бюджета
          </label>
        </template>
        <div class="flex wrap">
          <button type="button" class="soft" :disabled="!!pending" @click="back">Назад</button>
          <button v-if="destination==='new'" type="submit" class="primary" :disabled="!!pending||!!preview.createError">Создать и импортировать</button>
          <button v-else type="submit" class="danger" :disabled="!confirmed||!!pending||!!preview.replaceError">Заменить данные</button>
        </div>
      </form>
      <div v-if="pending" class="inline" role="status"><progress :aria-label="pending"/>{{pending}}</div>
      <Notice v-if="!preview" :error="error"/>
    </div>
  </Modal>
  <ReceiptStorage v-if="storage" @close="storage=false" @changed="batches"/>
</template>

<style scoped>
fieldset label {cursor:pointer}
select {width:100%;text-overflow:ellipsis;color:var(--ink)}
input[type=radio]:focus-visible {outline:2px solid var(--ring);outline-offset:2px}
</style>
