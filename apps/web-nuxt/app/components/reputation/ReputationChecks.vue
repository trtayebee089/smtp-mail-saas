<script setup lang="ts">
/** Blocklist results for one domain or IP: one pill per list, the list's raw answer as its tooltip. */
defineProps<{ checks: Array<{ list: string; status: string; response: string }> }>();
const STATUS: Record<string, string> = { clean: 'ok', listed: 'failed', error: 'warning' };
</script>

<template>
  <span v-if="!checks.length" class="muted small">not checked</span>
  <div v-else class="row wrap" style="gap: 6px">
    <span v-for="c in checks" :key="c.list" :title="c.response"><Pill :value="STATUS[c.status]" :label="`${c.list.split('.')[0]} ${c.status}`" /></span>
  </div>
</template>
