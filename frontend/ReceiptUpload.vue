<script setup lang="ts">
import {computed,nextTick,ref,useId} from 'vue'
import {accounts,api,changes,Failure,prefs,receiptCount,toast,type ExternalLink} from './model'
import Modal from './Modal.vue'
import Picker from './Picker.vue'
import Icon from './Icon.vue'
import Money from './Money.vue'

const p=defineProps<{operation?:{op:string;version:number};line?:{minor:string;asset:string;account:string};related?:string[];externalLinks?:ExternalLink[];fromAccount?:string}>()
const emit=defineEmits<{close:[];added:[id:string]}>()
const id=useId(),source=ref(''), account=ref(p.fromAccount||'')
const busy=ref(false), error=ref(''), warning=ref<HTMLElement>(), exception=ref(false), offsets=ref<string[]>([])
const pages=ref<{file:File;image:string;large:boolean}[]>([])
const total=computed(()=>pages.value.reduce((sum,page)=>sum+page.file.size,0))
const accept='image/jpeg,image/png,image/webp,application/pdf'
let request=crypto.randomUUID()
function reset(){
  request=crypto.randomUUID()
  error.value='';exception.value=false;offsets.value=[]
}
function fail(message:string){
  error.value=message
  nextTick(()=>warning.value?.focus())
}
function attach(input:HTMLInputElement,replace?:number){
  const files=Array.from(input.files||[])
  input.value=''
  if(!files.length)return
  const size=files.reduce((sum,f)=>sum+f.size,0)+total.value-(replace===undefined?0:pages.value[replace].file.size)
  if(files.some(f=>!f.size||f.size>16*1048576))return fail('Каждый файл должен быть непустым и занимать до 16 МиБ.')
  if(pages.value.length+files.length-Number(replace!==undefined)>20||size>40*1048576)
    return fail('Добавь до 20 файлов общим размером до 40 МиБ.')
  reset()
  for(const file of files){
    const i=replace??pages.value.length
    pages.value[i]={file,image:'',large:false}
    const page=pages.value[i]
    if(['image/jpeg','image/webp','image/png'].includes(file.type)){
      const reader=new FileReader()
      reader.onload=()=>{page.image=String(reader.result)}
      reader.readAsDataURL(file)
    }
  }
}
function move(i:number,by:number){
  reset()
  const [page]=pages.value.splice(i,1)
  if(by)pages.value.splice(i+by,0,page)
}
async function submit(once=false,fold?:number){
  if(busy.value)return
  if(!source.value.trim()&&!pages.value.length)return fail('Приложи файл, вставь текст чека или ссылку из QR-кода.')
  busy.value=true
  error.value='';exception.value=false;offsets.value=[]
  try{
    const purchase=p.line?{line:{...p.line,fold},once,related:p.related,externalLinks:p.externalLinks}:undefined
    const params={request,source:source.value.trim(),account:account.value,...p.operation}
    const body=new FormData()
    for(const [key,value] of Object.entries(params))body.set(key,String(value))
    if(purchase)body.set('purchase',JSON.stringify(purchase))
    for(const {file} of pages.value)body.append('pages[]',file)
    const result=pages.value.length?await api('uploadReceipt',body):await api('addReceipt',{...params,purchase})
    receiptCount.value=result.count
    changes.value++
    toast(result.duplicate?'Чек уже в бюджете':p.line?'Расход записан с чеком':p.operation?'Чек прикреплён':'Чек добавлен')
    emit('added',result.receipt.id)
  }catch(e){
    fail((e as Error).message)
    if(e instanceof Failure){exception.value=!!e.extras.allowOnce;offsets.value=e.extras.offsets||[]}
  }finally{busy.value=false}
}
</script>

<template>
  <Teleport to="body">
    <Modal :title="line?'Расход с чеком':operation?'Приложить чек':'Добавить чек'" :busy="busy" @close="emit('close')">
      <form class="receipt-upload" action="/api/uploadReceipt" method="post" enctype="multipart/form-data"
        aria-label="Загрузка чека" @submit.prevent="submit()">
        <fieldset class="stack" :disabled="busy">
          <legend class="micro muted" v-if="line">Спишем <Money :n="line.minor" :asset="line.asset" absolute/> и приложим чек к этому расходу.</legend>
          <legend class="micro muted" v-else-if="operation">Расход уже записан. Останется проверить товары.</legend>
          <legend class="micro muted" v-else>Один чек или счёт. Длинный чек можно снять частями.</legend>
          <div class="sources">
            <label class="soft" :for="id+'-camera'"><Icon name="camera"/>{{pages.length?'Ещё кадр':'Снять чек'}}
              <input :id="id+'-camera'" name="camera" type="file" accept="image/*" capture="environment" @change="attach($event.target as HTMLInputElement)">
            </label>
            <label class="soft" :for="id+'-files'"><Icon name="upload"/>Фото или PDF
              <input :id="id+'-files'" name="pages[]" type="file" :accept="accept" multiple @change="attach($event.target as HTMLInputElement)">
            </label>
          </div>
          <small>JPEG, PNG, WebP или PDF · до 16 МиБ на файл, 40 МиБ на чек. После полной проверки по QR сохраним фискальные данные и удалим снимки.</small>
          <ol v-if="pages.length" class="stack" role="list">
            <li v-for="(page,i) in pages" :key="i">
              <button v-if="page.image" type="button" class="thumb" :class="{large:page.large}" :aria-expanded="page.large" @click="page.large=!page.large">
                <img :src="page.image" :alt="'Снимок '+(i+1)">
              </button>
              <div class="field">
                <strong>{{i+1}}. {{page.file.name}}</strong>
                <div class="flex wrap">
                  <label class="link" :for="id+'-replace'+i">Заменить
                    <input :id="id+'-replace'+i" type="file" :name="'replace'+i" :aria-label="'Заменить файл '+(i+1)" :accept="accept"
                      @change="attach($event.target as HTMLInputElement,i)">
                  </label>
                  <button v-if="i>0" type="button" class="iconbtn" :aria-label="'Поднять файл '+(i+1)" @click="move(i,-1)"><Icon name="up"/></button>
                  <button v-if="i<pages.length-1" type="button" class="iconbtn" :aria-label="'Опустить файл '+(i+1)" @click="move(i,1)"><Icon name="down"/></button>
                  <button type="button" class="iconbtn negative" :aria-label="'Убрать файл '+(i+1)" @click="move(i,0)"><Icon name="trash" :size="17"/></button>
                </div>
              </div>
            </li>
          </ol>
          <div class="field">
            <label :for="id+'-source'">Ссылка из QR-кода или текст чека</label>
            <textarea :id="id+'-source'" name="source" rows="3" maxlength="32000" v-model="source" @input="reset"
              autocomplete="off" autocorrect="off" autocapitalize="off" spellcheck="false"></textarea>
          </div>
          <div class="field" v-if="!line&&!operation">
            <span>Счёт списания</span>
            <Picker create="account" v-model="account" :options="accounts.filter(a=>!a.hidden)" label="Счёт списания" empty="Определить автоматически" @pick="reset"/>
            <small>{{prefs.receiptAuto?'Если хватит данных, сразу внесём расход. Перед разбором проверь сумму.':'Расход появится после подтверждения.'}}</small>
          </div>
          <p v-if="error" ref="warning" class="warn" role="alert" tabindex="-1">{{error}}</p>
          <button v-if="exception" type="button" class="soft" @click="submit(true)">Разрешить один раз</button>
          <button v-for="(offset,i) in offsets" :key="offset" type="button" class="soft" @click="submit(false,i)">UTC{{offset}}</button>
          <button type="submit" class="primary">{{busy?'Отправляю…':line?'Внести расход с чеком':operation?'Прикрепить чек':'Добавить чек'}}</button>
        </fieldset>
      </form>
    </Modal>
  </Teleport>
</template>

<style scoped>
legend {padding:0 0 14px}
.sources {display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}
label:has(input[type=file]) {min-height:44px;cursor:pointer}
label:has(input:focus-visible) {outline:2px solid var(--ring);outline-offset:2px}
input[type=file] {position:absolute;clip-path:inset(50%);width:1px;min-height:1px;height:1px;padding:0}
ol {margin:0;padding:0;list-style:none}
li {display:flex;align-items:center;gap:12px;flex-wrap:wrap}
li .field {flex:1;min-width:160px;overflow-wrap:anywhere}
.thumb img {width:64px;height:84px;object-fit:cover;border-radius:6px}
.thumb.large,.thumb.large img {width:100%;height:auto}
@media (max-width:380px){.sources label {padding-inline:6px}}
</style>
