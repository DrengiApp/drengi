<script setup lang="ts">
import {inject,ref} from 'vue'
import {catalogRevision} from './catalog'
import {api,bootstrap,changes,requestKey,state,toast,type Asset,type Item} from './model'
import {useData} from './useData'
import Icon from './Icon.vue'
import Notice from './Notice.vue'
import BulkActions from './BulkActions.vue'

const {item}=defineProps<{item?:Item|Asset}>()
const busy=defineModel<boolean>('busy',{required:true})
const emit=defineEmits<{removed:[]}>()
const revision=inject(catalogRevision,ref(state.value!.revision)), request=requestKey()
const target=()=>item?{id:item.id,kind:'kind' in item?item.kind:'asset'}:null
const {data,loading,error:loadError}=useData('removalCheck',target)
const explain=ref(false),error=ref('')
async function remove(){
  if(!data.value||busy.value||loading.value||data.value.blocked)return
  if(!confirm('Удалить «'+data.value.name+'» навсегда?'))return
  busy.value=true
  try {
    await api('remove',request({...target(),revision:revision.value}))
    await bootstrap();changes.value++;toast('Элемент удалён')
    emit('removed')
  }catch(e){error.value=(e as Error).message}
  finally{busy.value=false}
}
</script>
<template>
  <template v-if="item">
    <Notice :error="error||loadError"/>
    <small v-if="explain&&data?.blocked" role="status">{{data.blocked}}</small>
    <div class="between wrap catalog-actions">
      <button v-if="data?.blocked" type="button" class="link muted" :title="data.blocked" :aria-expanded="explain"
        aria-label="Почему нельзя удалить" @click="explain=!explain"><Icon name="lock" :size="15"/>Удалить</button>
      <button v-else class="link negative" type="button" :disabled="busy||loading||!data" @click="remove">Удалить</button>
      <BulkActions :item="item" :disabled="busy||revision!==state?.revision" @done="emit('removed')"/>
      <slot/>
    </div>
  </template>
  <slot v-else/>
</template>
