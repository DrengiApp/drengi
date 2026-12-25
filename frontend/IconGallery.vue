<script setup lang="ts">
import {computed,nextTick,ref} from 'vue'
import {api,bootstrap,changes,Failure,icon,requestKey,state} from './model'
import Icon from './Icon.vue'
import Modal from './Modal.vue'
import Notice from './Notice.vue'

const p=defineProps<{manage?:boolean;avatar?:boolean;folder?:boolean;revision?:number;disabled?:boolean}>()
const fallback=computed(()=>p.avatar?'person':p.folder?'folder':'wallet')
const model=defineModel<string>({default:''})
const emit=defineEmits<{updated:[version:number]}>()
const open=ref(false), busy=ref(false), confirming=ref(false), error=ref(''), selected=ref('')
const input=ref<HTMLInputElement>(), grid=ref<HTMLElement>()
const ids=computed(()=>Object.keys(state.value!.icons))
const token=computed(()=>selected.value && state.value?.iconTokens[selected.value])
const usage=computed(()=>Map.groupBy(state.value!.objects.filter(o=>o.icon),o=>o.icon))
const users=computed(()=>usage.value.get(selected.value)||[])
let request=requestKey()
function select(id:string){
  selected.value=id
  confirming.value=false
  error.value=''
}
function start(){
  select(model.value)
  open.value=true
  reveal()
}
function reveal(){
  nextTick(()=>grid.value?.querySelector('[aria-pressed=true]')?.scrollIntoView({block:'nearest'}))
}

async function pixels(file:File){
  if(file.size>5*1024*1024)throw Error('Выбери изображение до 5 МБ.')
  const header=String.fromCharCode(...new Uint8Array(await file.slice(0,12).arrayBuffer()))
  if(!(header.startsWith('\x89PNG\r\n\x1a\n')||header.startsWith('\xff\xd8\xff')||
      (header.startsWith('RIFF')&&header.slice(8)==='WEBP')))throw Error('Выбери PNG, JPEG или WebP.')
  const image=await createImageBitmap(file).catch(()=>{throw Error('Не удалось открыть изображение.')})
  try{
    const canvas=document.createElement('canvas')
    canvas.width=canvas.height=64
    const ctx=canvas.getContext('2d')!
    ctx.imageSmoothingQuality='high'
    const k=64/Math.max(image.width,image.height),w=image.width*k,h=image.height*k
    ctx.drawImage(image,(64-w)/2,(64-h)/2,w,h)
    return btoa(String.fromCharCode(...ctx.getImageData(0,0,64,64).data))
  }finally{image.close()}
}

async function edit(file?:File|'rotate'){
  if(busy.value||(!file&&!confirming.value))return
  if(file==='rotate'&&!confirm('Сменить публичную ссылку на иконку? Старая ссылка сразу перестанет работать.'))return
  busy.value=true;error.value=''
  try{
    const change=file==='rotate'?{rotate:selected.value,previous:token.value}:file?{pixels:await pixels(file)}:{remove:selected.value}
    const result=await api('icon',request({...change,revision:p.revision}))
    emit('updated',result.version)
    if(!file && model.value===selected.value)model.value=''
    select(file?result.op:'')
    await bootstrap();changes.value++
    reveal()
  }catch(e){
    if(e instanceof Failure && e.extras.existing){select(e.extras.existing);reveal()}
    error.value=(e as Error).message
  }finally{
    if(input.value)input.value.value=''
    busy.value=false;confirming.value=false
  }
}
</script>
<template>
  <button v-if="manage" type="button" class="soft" @click="start"><Icon name="image" :size="17"/>Иконки</button>
  <button v-else type="button" class="account-icon" :class="{avatar}" :title="avatar?'Сменить аватар':'Сменить иконку'" :aria-label="avatar?'Аватар участника':folder?'Иконка папки':'Иконка счёта'" :disabled="disabled" @click="start">
    <img v-if="icon(model)" :src="icon(model)" alt=""><Icon v-else :name="fallback" :size="23"/>
    <Icon class="pencil" name="edit" :size="15"/>
  </button>
  <Modal v-if="open" :title="avatar?'Аватар участника':'Иконки счетов'" :busy="busy" @close="open=false">
    <div class="between wrap">
      <input type="file" hidden accept="image/png,image/jpeg,image/webp" ref="input" aria-label="Файл иконки"
        @change="input?.files?.[0]&&edit(input.files[0])">
      <button class="soft" :disabled="busy" @click="input?.click()"><Icon name="upload" :size="17"/>Загрузить</button>
      <small>PNG, JPEG, WebP · до 5 МБ</small>
    </div>
    <div class="icon-gallery" ref="grid">
      <button v-if="!manage" :aria-pressed="!selected" aria-label="Стандартная иконка" :disabled="busy" @click="select('')"><Icon :name="fallback" :size="24"/></button>
      <button v-for="(id,i) of ids" :key="id" :aria-pressed="selected===id" :disabled="busy"
        :aria-label="'Иконка '+(i+1)" :title="usage.get(id)?.map(o=>o.name).join(', ')||'Свободна'" @click="select(id)">
        <img :src="icon(id)" alt="">
      </button>
    </div>
    <div class="between icon-status">
      <small v-if="!selected">{{!manage?'Стандартная иконка':ids.length?'':'Загруженных иконок пока нет.'}}</small>
      <small v-else-if="users.length" class="icon-uses">{{users.map(o=>o.name).join(', ')}}</small>
      <template v-else-if="confirming">
        <strong>Удалить иконку?</strong>
        <div class="flex"><button class="danger" :disabled="busy" @click="edit()">Удалить</button>
          <button class="link" :disabled="busy" @click="confirming=false">Отмена</button></div>
      </template>
      <template v-else><small>Не используется</small>
        <button class="link negative" :disabled="busy" @click="confirming=true">Удалить иконку</button></template>
    </div>
    <div v-if="manage && ids.length" class="between icon-links">
      <template v-if="token">
        <a class="link" :href="'/icons/'+token+'.png'" target="_blank" rel="noreferrer">Публичная ссылка</a>
        <button v-if="state?.viewer.admin" type="button" class="link" :disabled="busy||confirming" @click="edit('rotate')">Сменить ссылку</button>
      </template>
    </div>
    <Notice :error="error"/>
    <button v-if="!manage" class="primary" :disabled="busy||confirming||!!selected&&!icon(selected)" @click="model=selected;open=false">Выбрать</button>
  </Modal>
</template>
