<script setup lang="ts">
import {ref} from 'vue'
import {account} from './model'
import Icon from './Icon.vue'

const emit=defineEmits<{setup:[]}>()
const show=ref(history.state?.offerOtp===true)
if(show.value)history.replaceState({...history.state,offerOtp:false},'')
</script>

<template>
  <aside v-if="show && account?.login && !account.otp" class="offer flex wrap" aria-label="Защита аккаунта">
    <div>
      <strong class="inline mint"><Icon name="shield" :size="18"/>Защити аккаунт</strong>
      <p>Подключи одноразовые коды для входа во все твои бюджеты.</p>
    </div>
    <button class="soft" @click="show=false;emit('setup')">Настроить 2FA</button>
    <button class="link" @click="show=false">Больше не предлагать</button>
  </aside>
</template>

<style scoped>
.offer {padding:14px;border:1px solid var(--rule);border-radius:14px;background:var(--soft);gap:8px 16px}
.offer.frame {margin-top:14px}
.offer div {flex:1 1 270px}
.offer p {font-size:.92rem;margin-top:3px}
.offer button {min-height:42px}
@media (max-width:374px) {
  .offer {column-gap:10px}
  .offer .soft {padding-inline:9px}
}
</style>
