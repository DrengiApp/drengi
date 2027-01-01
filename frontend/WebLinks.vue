<script setup lang="ts">
import {computed,nextTick,ref} from 'vue'
import {toast,type ExternalLink} from './model'
import Icon from './Icon.vue'
import Modal from './Modal.vue'
import Notice from './Notice.vue'

const p=defineProps<{links:ExternalLink[];version?:number;draft?:boolean;rename:(link:ExternalLink)=>void|Promise<void>}>()
const emit=defineEmits<{remove:[index:number]}>()
const rows=computed(()=>p.links.map(link=>{
  const {host,pathname,search,hash}=new URL(link.url)
  const path=pathname+search+hash
  return {...link,host,tail:path==='/'?'':path.length>33?path.slice(0,15)+'…'+path.slice(-14):path}
}))
const editing=ref<ExternalLink>(),manual=ref(''),busy=ref(false),error=ref('')
const field=ref<HTMLInputElement>()
let openedVersion:number|undefined
async function copy(url:string){
  try{await navigator.clipboard.writeText(url);toast('Ссылка скопирована')}
  catch{manual.value=url;await nextTick();field.value?.select()}
}
function edit(link:ExternalLink){
  openedVersion=p.version
  editing.value={url:link.url,title:link.title}
  error.value=''
}
async function save(){
  if(!editing.value||busy.value)return
  if(p.version!==openedVersion){error.value='Операцию уже изменили. Открой её заново.';return}
  busy.value=true
  try{
    await p.rename({...editing.value,title:editing.value.title.trim()})
    editing.value=undefined
  }catch(e){error.value=(e as Error).message}
  finally{busy.value=false}
}
</script>
<template>
  <div class="web-links" :class="{draft}">
    <div v-for="(item,i) in rows" :key="item.url" class="web-link">
      <a :href="item.url" target="_blank" rel="noopener noreferrer" :title="item.url">
        <Icon name="link" :size="16"/>
        <span v-if="item.title"><bdi>{{item.title}}</bdi> <small dir="ltr">{{item.host}}</small></span>
        <span v-else dir="ltr">{{item.host}}<span class="muted">{{item.tail}}</span></span>
      </a>
      <button class="iconbtn" type="button" aria-label="Скопировать адрес" title="Скопировать адрес" @click="copy(item.url)"><Icon name="copy" :size="16"/></button>
      <button class="iconbtn" type="button" :aria-label="item.title?'Изменить название ссылки':'Дать ссылке название'"
        :title="item.title?'Изменить название ссылки':'Дать ссылке название'" @click="edit(item)"><Icon name="edit" :size="16"/></button>
      <button v-if="draft" class="iconbtn" type="button" aria-label="Убрать ссылку" title="Убрать ссылку" @click="emit('remove',i)"><Icon name="close" :size="16"/></button>
    </div>
    <Modal v-if="editing" title="Название ссылки" :busy="busy" @close="editing=undefined">
      <small class="address" dir="ltr">{{editing.url}}</small>
      <input v-model="editing.title" aria-label="Название ссылки" autofocus maxlength="160" autocomplete="off"
        placeholder="Без названия" :disabled="busy" @keydown.enter.stop.prevent="!$event.isComposing&&save()">
      <Notice :error="error"/>
      <button class="primary" type="button" :disabled="busy" @click="save">{{draft?'Готово':'Сохранить'}}</button>
    </Modal>
    <Modal v-if="manual" title="Скопируй адрес" @close="manual=''">
      <input ref="field" aria-label="Адрес" readonly :value="manual" @focus="field?.select()">
    </Modal>
  </div>
</template>
<style scoped>
.web-links {display:grid;gap:5px;min-width:0}
.draft {margin-top:8px}
.web-link {display:flex;align-items:center;background:var(--tint);padding:3px 4px 3px 11px;border-radius:9px}
.web-link a {flex:1;min-width:0;display:flex;align-items:center;gap:9px;color:var(--ink);text-decoration:none;overflow-wrap:anywhere;font-size:.92rem;min-height:35px}
.web-link a:hover,.web-link a svg {color:var(--mint-text)}
.web-link small {margin-left:4px}
.address {overflow-wrap:anywhere;max-height:25vh;overflow:auto}
@media(pointer:coarse){.web-link .iconbtn {width:42px;height:42px}}
</style>
