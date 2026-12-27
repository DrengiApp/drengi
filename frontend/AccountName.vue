<script setup lang="ts">
import {computed} from 'vue'
import {icon,items,label} from './model'
import Icon from './Icon.vue'
const p=defineProps<{account:string;arrow?:'→'|'←'}>()
const src=computed(()=>icon(items.value[p.account]?.icon))
</script>
<template>
  <span class="op-account">
    <span class="sep" v-if="arrow">{{arrow}}</span>
    <img v-if="src" :src="src" alt=""><Icon v-else name="wallet" :size="16"/>
    <span>{{label(account)}}<slot/></span>
  </span>
</template>
