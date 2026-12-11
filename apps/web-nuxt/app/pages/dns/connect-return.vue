<script setup lang="ts">
/** Domain Connect sends the browser back here with ?state=…[&error=…]. Public DNS decides the outcome. */
const route = useRoute();
const res = ref<any>(null);
const err = ref<string | null>(null);
onMounted(() => {
  const state = route.query.state as string | undefined;
  if (!state) { err.value = 'This page is opened by the DNS provider after a Domain Connect approval. No state was given.'; return; }
  api<any>('/api/domain-connect/complete', { method: 'POST', body: { state, error: (route.query.error as string | undefined) ?? null } })
    .then((r) => { res.value = r; }).catch((e) => { err.value = e.message; });
});
const tone = computed(() => (res.value?.status === 'verified' ? 'info' : res.value?.status === 'incomplete' ? 'warn' : 'bad'));
</script>

<template>
  <div class="page stack" style="gap: 18px; max-width: 720px">
    <div class="card">
      <div class="card-h"><Icon name="zap" /><h3>Domain Connect</h3></div>
      <div class="card-b stack">
        <div v-if="!res && !err" class="stack"><Skeleton :h="18" :w="320" /><div class="muted small">Checking public DNS…</div></div>
        <Notice v-if="err" tone="bad">{{ err }}</Notice>
        <template v-if="res">
          <Notice :tone="tone">{{ res.message ?? res.status }}</Notice>
          <div class="row"><button class="btn primary" @click="navigateTo('/dns')">Back to DNS</button></div>
        </template>
      </div>
    </div>
  </div>
</template>
