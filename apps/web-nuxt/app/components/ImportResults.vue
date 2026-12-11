<script setup lang="ts">
const props = defineProps<{ res: { summary: { total: number; created: number; duplicate: number; invalid: number }; results: Array<{ row: number; value: string; result: string; message?: string }> } }>();
const problems = computed(() => props.res.results.filter((r) => r.result !== 'created'));
</script>

<template>
  <div class="stack">
    <div class="row wrap">
      <span class="pill ok">{{ res.summary.created }} created</span>
      <span class="pill warn">{{ res.summary.duplicate }} duplicate</span>
      <span class="pill bad">{{ res.summary.invalid }} invalid</span>
      <span class="muted small">of {{ res.summary.total }} rows</span>
    </div>
    <div v-if="problems.length" class="card table-wrap" style="max-height: 220px; overflow-y: auto">
      <table class="t">
        <thead><tr><th>Row</th><th>Value</th><th>Result</th><th>Reason</th></tr></thead>
        <tbody>
          <tr v-for="p in problems.slice(0, 200)" :key="p.row">
            <td>{{ p.row }}</td><td class="mono">{{ p.value }}</td>
            <td><Pill :value="p.result === 'invalid' ? 'failed' : 'warning'" :label="p.result" /></td>
            <td class="small">{{ p.message }}</td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>
