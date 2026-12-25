<script setup lang="ts">
import {computed,nextTick,ref} from 'vue'
import {accounts,archivedBy,favoriteAccounts,groupAccounts,icon,items,path,prefs,state,toggleFavorite} from './model'
import {treeRows,type TreeRow} from './tree'
import AccountFavorite from './AccountFavorite.vue'
import Icon from './Icon.vue'
import Modal from './Modal.vue'
import Picker from './Picker.vue'

const open=ref(false)
const available=computed(()=>groupAccounts.value.filter(o=>!o.hidden&&!favoriteAccounts.value.includes(o.id)))
const rows=computed(()=>treeRows(groupAccounts.value,favoriteAccounts.value.map(id=>items.value[id]),[],favoriteAccounts.value))
const parent=(r:TreeRow)=>r.guides?.at(-1)?.id
const groups=computed(()=>Map.groupBy(rows.value,parent))
const siblings=(r:TreeRow)=>groups.value.get(parent(r))!
function move(row:TreeRow,step:number,event:MouseEvent){
  const children=Map.groupBy(rows.value,parent)
  const group=children.get(parent(row))!,i=group.indexOf(row)
  const other=group[i+step]
  if(!other)return
  group[i]=other
  group[i+step]=row
  const order:string[]=[]
  function visit(id?:string){
    for(const r of children.get(id)||[]){
      if(favoriteAccounts.value.includes(r.id))order.push(r.id)
      visit(r.id)
    }
  }
  visit()
  prefs.favoriteAccounts=order
  const button=event.currentTarget as HTMLButtonElement
  if(button===document.activeElement)nextTick(()=>button.focus())
}
</script>

<template>
  <button type="button" class="link my-choices" aria-haspopup="dialog" @click="open=true"><Icon name="star" :size="17"/>Мой выбор</button>
  <Modal v-if="open" title="Мой выбор" @close="open=false">
    <small>Только для меня в бюджете «{{state!.book.name}}»</small>
    <div class="field">
      <span>Счёт по умолчанию</span>
      <Picker v-model="prefs.defaultAccount" :options="accounts.filter(a=>!a.hidden)" label="Счёт по умолчанию" empty="Автоматически"/>
    </div>
    <h3>Избранное</h3>
    <label class="inline"><input type="checkbox" v-model="prefs.showAccountShortcuts">Показывать избранные счета в форме ввода</label>
    <div v-if="rows.length" class="favorite-list">
      <div v-for="r of rows" :key="r.id" class="flex" :class="{folder:r.folder}">
        <span class="twigs" aria-hidden="true"><i v-for="g of r.guides" :key="g.id" :class="{trunk:g.trunk}"></i></span>
        <img v-if="icon(r.icon)" :src="icon(r.icon)" alt="">
        <Icon v-else :name="r.folder?'folder':'wallet'" :size="17"/>
        <span class="choice-name">{{r.name}} <small v-if="archivedBy.has(r.id)">Архив</small></span>
        <template v-if="siblings(r).length>1">
          <button type="button" class="iconbtn" :aria-label="'Выше · '+(path(r.id)||r.name)" :aria-disabled="siblings(r)[0]===r" @click="move(r,-1,$event)"><Icon name="up"/></button>
          <button type="button" class="iconbtn" :aria-label="'Ниже · '+(path(r.id)||r.name)" :aria-disabled="siblings(r).at(-1)===r" @click="move(r,1,$event)"><Icon name="down"/></button>
        </template>
        <AccountFavorite v-if="items[r.id]" :id="r.id"/>
      </div>
    </div>
    <Picker v-if="available.length" :options="available" show-all label="Счёт или папка" placeholder="Добавить в избранное" glyph="add" model-value="" @update:model-value="$event && toggleFavorite($event)"/>
  </Modal>
</template>
