<script setup lang="ts">
import {ref,onMounted,onBeforeUnmount} from 'vue'
import Icon from './Icon.vue'
defineProps<{title:string;wide?:boolean;busy?:boolean;back?:()=>void;backLabel?:string}>()
const emit=defineEmits<{close:[]}>()
const dialog=ref<HTMLDialogElement>()
onMounted(()=>dialog.value?.showModal())
onBeforeUnmount(()=>dialog.value?.close())
const outside=ref(false)
</script>

<template>
  <dialog ref="dialog" :aria-label="title" class="modal" :class="{wide}" @cancel.prevent="!busy && emit('close')"
    @pointerdown="outside=$event.target===dialog" @click.self="outside && !busy && emit('close')">
    <div class="modal-inner">
      <header class="between">
        <button v-if="back" class="iconbtn" type="button" :aria-label="backLabel||'Назад к настройкам'" :disabled="busy" @click="back"><Icon name="prev"/></button>
        <slot name="leading"/><h2>{{title}}</h2><slot name="actions"/>
        <button class="iconbtn" type="button" aria-label="Закрыть" :disabled="busy" @click="emit('close')"><Icon name="close"/></button>
      </header>
      <slot/>
    </div>
  </dialog>
</template>
