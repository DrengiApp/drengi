<script setup lang="ts">
import {computed,ref} from 'vue'
import {favoriteAccounts,icon,label as nameOf,path} from './model'
import {activeAccountTree,type TreeRow} from './tree'
import Icon from './Icon.vue'
import Modal from './Modal.vue'

const props=defineProps<{account:string;other?:string;label:string}>()
const emit=defineEmits<{pick:[id:string]}>()
const folder=ref('')
const shortcuts=computed(()=>{
  const favorites=new Set(favoriteAccounts.value)
  return activeAccountTree.value.filter(r=>favorites.has(r.id) && (props.other===undefined || r.id!==props.other && r.id!==props.account))
})
const choices=computed(()=>activeAccountTree.value.flatMap(r=>{
  const i=r.guides?.findIndex(g=>g.id===folder.value)??-1
  if(r.folder||i<0)return []
  return [{...r,hint:r.guides?.slice(i+1).map(g=>nameOf(g.id)).join(' / ')}]
}))
function choose(r:TreeRow){
  if(r.folder){folder.value=r.id;return}
  if(props.account!==r.id)emit('pick',r.id)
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
    <Modal v-if="folder" :title="nameOf(folder)" class="shortcut-folder" @close="folder=''">
      <div class="pick-list">
        <button v-for="r of choices" :key="r.id" type="button" class="pick-value" :disabled="other===r.id" :aria-pressed="account===r.id"
          :autofocus="account===r.id" @click="choose(r)">
          <img v-if="icon(r.icon)" :src="icon(r.icon)" alt="">
          <span class="choice-name">{{r.name}}<small v-if="r.hint">{{r.hint}}</small></span>
          <Icon v-if="account===r.id" name="check" :size="16"/>
        </button>
      </div>
    </Modal>
  </div>
</template>
