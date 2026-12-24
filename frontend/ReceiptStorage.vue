<script setup lang="ts">
import {ref,useId} from 'vue'
import {api,iso,saveDownload,state} from './model'
import Modal from './Modal.vue'
import {useData} from './useData'

const emit=defineEmits<{close:[];changed:[]}>()
const id=useId(),from=ref(''),to=ref(''),busy=ref(false),saved=ref(false),error=ref(''),removed=ref<number>()
const period=()=>({from:from.value,to:to.value})
const {data,error:periodError,loading,refresh}=useData('storedReceipts',()=>({period:period()}),250)
type Batch=NonNullable<typeof data.value>['batches'][number]
const downloaded=ref<{batch:Batch;name:string}>()
function summary(b:Batch){
  const dates=b.first===b.last?iso(b.first):iso(b.first)+' – '+iso(b.last)
  const size=b.bytes<10486?b.bytes.toLocaleString('ru')+' Б':(b.bytes/1048576).toLocaleString('ru',{maximumFractionDigits:2})+' МиБ'
  return dates+' · Файлов '+b.count+' · '+size
}
async function download(batch:Batch){
  if(busy.value)return
  busy.value=true
  error.value='';saved.value=false;removed.value=undefined
  try{
    const file=await api('exportReceiptFiles',{token:batch.id,period:period()})
    saveDownload(file)
    downloaded.value={batch,name:file.name}
  }catch(e){error.value=(e as Error).message;refresh()}
  finally{busy.value=false}
}
async function release(){
  if(!saved.value||!downloaded.value||busy.value)return
  busy.value=true
  error.value=''
  try{
    const result=await api('releaseReceiptFiles',{period:period(),token:downloaded.value.batch.id,confirmed:true})
    removed.value=result.removed
  }catch(e){error.value=(e as Error).message}
  finally{
    downloaded.value=undefined;busy.value=false;refresh()
    emit('changed')
  }
}
</script>

<template>
  <Modal title="Оригиналы за период" :busy="busy" @close="$emit('close')">
    <strong class="mint">{{state?.book.name}}</strong>
    <template v-if="downloaded">
      <strong>{{summary(downloaded.batch)}}</strong>
      <p class="filename">{{downloaded.name}}</p>
      <p>Сейчас оригиналы остаются в бюджете. Если убрать их, участникам для просмотра фото и PDF понадобится этот ZIP. Позиции, правила и расходы сохранятся.</p>
      <label class="inline" :for="id+'-saved'">
        <input type="checkbox" :id="id+'-saved'" name="saved" v-model="saved" :disabled="busy">
        Архив сохранён и проверен
      </label>
      <button type="button" class="soft" :disabled="busy" @click="downloaded=undefined">Оставить оригиналы</button>
      <button type="button" class="danger" :disabled="busy||!saved" @click="release">Убрать оригиналы из бюджета</button>
    </template>
    <template v-else>
      <p>Только разобранные чеки по дате покупки. Оставь даты пустыми, чтобы выбрать всё. После скачивания каждой части можно отдельно освободить место.</p>
      <div class="dates">
        <label class="field" :for="id+'-from'">С даты<input :id="id+'-from'" type="date" name="from" v-model="from" :disabled="busy"></label>
        <label class="field" :for="id+'-to'">По дату<input :id="id+'-to'" type="date" name="to" v-model="to" :disabled="busy"></label>
      </div>
      <p v-if="removed" role="status">Из бюджета убрано файлов — {{removed}}. Их можно вернуть через «Восстановить оригиналы из ZIP».</p>
      <p v-if="loading||busy" class="micro" role="status">{{busy?'Собираю архив…':'Ищу оригиналы…'}}</p>
      <p v-else-if="periodError" class="warn" role="alert">{{periodError}}</p>
      <p v-else-if="!data?.batches.length" class="empty">В этом периоде нет сохранённых оригиналов разобранных чеков.</p>
      <div class="field" v-for="(batch,i) in data?.batches" :key="batch.id">
        <small>{{summary(batch)}}</small>
        <button type="button" class="soft" :disabled="busy||loading" @click="download(batch)">Скачать часть {{i+1}} из {{data?.batches.length}}</button>
      </div>
    </template>
    <p v-if="error" class="warn" role="alert">{{error}}</p>
  </Modal>
</template>

<style scoped>
.dates {display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px}
.filename {overflow-wrap:anywhere}
</style>
