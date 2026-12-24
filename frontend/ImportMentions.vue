<script setup lang="ts">
import type {ImportTags,TagMode} from './model'

defineProps<{plan:ImportTags;pending:boolean;dirty?:boolean}>()
const mode=defineModel<TagMode>({required:true})
</script>

<template>
  <div v-if="plan.mentioned.length||plan.newTags.length" class="import-tags">
    <div class="field">
      <strong v-if="plan.mentioned.length">Теги в комментариях · {{plan.mentioned.length}}</strong>
      <small v-if="plan.mentioned.length" class="names">{{plan.mentioned.map(s=>'['+s+']').join(' ')}}</small>
      <small v-if="!dirty&&plan.newTags.length" class="names"><b>К созданию · {{plan.newTags.length}}</b> — {{plan.newTags.join(', ')}}</small>
      <small v-if="plan.mentioned.length&&mode!=='link'">Теги, указанные отдельно, сохранятся.</small>
    </div>
    <select v-if="plan.mentioned.length" v-model="mode" :disabled="pending" aria-label="Теги в комментариях">
      <option value="link">Связать с тегами [Пример]</option>
      <option value="wide">Заменить скобки ［Пример］</option>
      <option value="plain">Убрать скобки · Пример</option>
    </select>
  </div>
</template>

<style scoped>
.import-tags {display:flex;align-items:center;gap:8px 18px;flex-wrap:wrap;border:1px solid var(--edge);border-radius:12px;padding:12px}
.field {flex:1 1 17rem;min-width:0}
.names {overflow-wrap:anywhere;max-height:5.5em;overflow:auto}
select {width:auto;max-width:100%;flex:0 1 auto;min-height:42px;padding:9px 8px;background:var(--well);color:var(--ink);border:1px solid var(--edge);border-radius:9px;font:inherit}
</style>
