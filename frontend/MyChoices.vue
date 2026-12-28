<script setup lang="ts">
import {computed,nextTick,ref} from 'vue'
import {accounts,archivedBy,canFavorite,favoriteFields,favoriteIds,favoriteName,items,prefs,state,toggleFavorite,units,type Choice,type FavoriteKind} from './model'
import {treeLevels,treeRows,type TreeRow} from './tree'
import AccountTreeIcon from './AccountTreeIcon.vue'
import FavoriteButton from './FavoriteButton.vue'
import Icon from './Icon.vue'
import Modal from './Modal.vue'
import Picker from './Picker.vue'

const p=defineProps<{kind:FavoriteKind;options:Choice[]}>()
const labels={account:'Счёт или папка',category:'Категория',source:'Источник',tag:'Тег',asset:'Валюта'}
const headings={account:'Избранное',category:'Избранные категории',source:'Избранные источники',tag:'Избранные теги',asset:'Избранные валюты'}
const open=ref(false)
const ids=computed(()=>favoriteIds(p.kind))
const available=computed(()=>p.options.filter(o=>!o.hidden&&canFavorite(p.kind,o.id)&&!ids.value.includes(o.id)))
const rows=computed<TreeRow[]>(()=>p.kind==='asset'?ids.value.map(id=>units.value[id])
  :treeRows(p.options,ids.value.map(id=>items.value[id]),[],ids.value))
const name=(r:TreeRow)=>favoriteName(p.kind,r.id)||r.name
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
      if(ids.value.includes(r.id))order.push(r.id)
      visit(r.id)
    }
  }
  visit()
  prefs[favoriteFields[p.kind]]=order
  const button=event.currentTarget as HTMLButtonElement
  if(button===document.activeElement)nextTick(()=>button.focus())
}
</script>

<template>
  <button type="button" class="link my-choices" aria-haspopup="dialog" @click="open=true"><Icon name="star" :size="17"/>Мой выбор</button>
  <Modal v-if="open" title="Мой выбор" @close="open=false">
    <small>Только для меня в бюджете «{{state!.book.name}}»</small>
    <div v-if="kind==='account'" class="field">
      <span>Счёт по умолчанию</span>
      <Picker v-model="prefs.defaultAccount" :options="accounts.filter(a=>!a.hidden)" label="Счёт по умолчанию" empty="Автоматически"/>
    </div>
    <h3>{{headings[kind]}}</h3>
    <label v-if="kind==='account'" class="inline"><input type="checkbox" v-model="prefs.showAccountShortcuts">Показывать избранные счета в форме ввода</label>
    <div v-if="rows.length" class="favorite-list" :style="{'--levels':treeLevels(rows)}">
      <div v-for="r of rows" :key="r.id" class="flex wrap" :style="{'--depth':r.guides?.length||0}"
        :class="{folder:r.folder||r.branch,sortable:siblings(r).length>1}">
        <span class="twigs" aria-hidden="true"><i v-for="g of r.guides" :key="g.id" :class="{trunk:g.trunk}"></i></span>
        <AccountTreeIcon v-if="kind==='account'" :row="r"/>
        <span class="choice-name">{{kind==='asset'?name(r):r.name}} <small v-if="kind==='asset'?r.hidden:archivedBy.has(r.id)">Архив</small></span>
        <template v-if="siblings(r).length>1">
          <button type="button" class="iconbtn" :aria-label="'Выше · '+name(r)" :aria-disabled="siblings(r)[0]===r" @click="move(r,-1,$event)"><Icon name="up"/></button>
          <button type="button" class="iconbtn" :aria-label="'Ниже · '+name(r)" :aria-disabled="siblings(r).at(-1)===r" @click="move(r,1,$event)"><Icon name="down"/></button>
        </template>
        <FavoriteButton :kind="kind" :id="r.id"/>
      </div>
    </div>
    <Picker v-if="available.length" :options="available" show-all :label="labels[kind]" placeholder="Добавить в избранное" glyph="add" model-value="" @update:model-value="$event && toggleFavorite(kind,$event)"/>
    <p v-else-if="!rows.length" class="muted">Пока нечего добавить</p>
  </Modal>
</template>
