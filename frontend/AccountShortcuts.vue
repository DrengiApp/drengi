<script setup lang="ts">
import {computed,ref} from 'vue'
import {favoriteAccounts,icon,items,label as nameOf,path} from './model'
import {activeAccountTree,treeLevels,type TreeRow} from './tree'
import CatalogForm from './CatalogForm.vue'
import AccountTreeIcon from './AccountTreeIcon.vue'
import Icon from './Icon.vue'
import Modal from './Modal.vue'

const props=defineProps<{account:string;other?:string;label:string}>()
const emit=defineEmits<{pick:[id:string]}>()
const folder=ref(''),creating=ref(false)
const shortcuts=computed(()=>{
  const favorites=new Set(favoriteAccounts.value)
  return activeAccountTree.value.filter(r=>favorites.has(r.id) && (props.other===undefined || r.id!==props.other && r.id!==props.account))
})
const choices=computed(()=>activeAccountTree.value.flatMap(r=>{
  const guides=r.guides||[],i=guides.findIndex(g=>g.id===folder.value)
  return i<0?[]:[{...r,guides:guides.slice(i+1)}]
}))
function choose(r:TreeRow){
  if(r.folder){folder.value=r.id;return}
  pick(r.id)
}
function pick(id:string){
  creating.value=false
  if(props.account!==id)emit('pick',id)
  folder.value=''
}
</script>

<template>
  <div v-if="shortcuts.length" class="account-shortcuts" role="group" :aria-label="label">
    <button v-for="r of shortcuts" :key="r.id" type="button" :aria-pressed="r.folder||other!==undefined?undefined:account===r.id"
      :aria-haspopup="r.folder?'dialog':undefined" :title="path(r.id)" @mousedown="!r.folder && $event.preventDefault()" @click="choose(r)">
      <span class="chip">
        <img v-if="icon(r.icon)" :src="icon(r.icon)" alt="">
        <Icon v-else-if="r.folder" name="folder" :size="14"/>
        <span>{{r.name}}</span>
        <Icon v-if="r.folder||other===undefined" :name="r.folder?'down':'check'" :size="13"/>
      </span>
    </button>
    <CatalogForm v-if="folder&&creating" kind="account" :seed="{name:'',parent:folder,debt:items[folder]?.debt}" @close="creating=false" @saved="pick"/>
    <Modal v-else-if="folder" :title="nameOf(folder)" class="shortcut-folder" @close="folder=''">
      <template #actions><button type="button" class="iconbtn chosen" title="Создать счёт" aria-label="Создать счёт" @click="creating=true"><Icon name="add"/></button></template>
      <div class="pick-list" :style="{'--levels':treeLevels(choices)}">
        <component v-for="r of choices" :key="r.id" :is="r.folder?'div':'button'" :class="r.folder?'folder':'pick-value'"
          v-bind="r.folder?{}:{type:'button',disabled:other===r.id,'aria-pressed':account===r.id,autofocus:account===r.id,onClick:()=>choose(r)}">
          <span class="twigs" aria-hidden="true"><i v-for="g of r.guides" :key="g.id" :class="{trunk:g.trunk}"></i></span>
          <AccountTreeIcon :row="r"/>
          <span class="choice-name">{{r.name}}</span>
          <Icon v-if="account===r.id" name="check" :size="16"/>
        </component>
      </div>
    </Modal>
  </div>
</template>
