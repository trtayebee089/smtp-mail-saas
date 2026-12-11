<script setup lang="ts">
defineProps<{ r: any }>();
const emit = defineEmits<{ close: [] }>();
const LABEL: Record<string, string> = { linked: 'linked', already_linked: 'already linked', no_account: 'needs an API account', not_found: 'zone not found', no_api: 'no API: use Domain Connect or paste', error: 'error' };
const TONE: Record<string, string> = { linked: 'ok', already_linked: 'ok', no_account: 'warn', not_found: 'warn', no_api: 'neutral', error: 'bad' };
</script>

<template>
  <div class="card" data-stagger>
    <div class="card-h"><Icon name="zap" /><h3>Detection result</h3><span class="spacer" /><button class="btn sm ghost" @click="emit('close')"><Icon name="x" />Close</button></div>
    <div class="card-b stack">
      <div class="row wrap"><span v-for="(v, k) in r.summary" :key="k" :class="['pill', TONE[k]]">{{ String(v) }} {{ LABEL[k] ?? k }}</span></div>
      <div class="table-wrap" style="max-height: 240px; overflow-y: auto">
        <table class="t">
          <tbody>
            <tr v-for="x in r.results.filter((x: any) => x.result !== 'linked' && x.result !== 'already_linked').slice(0, 200)" :key="x.domainId">
              <td>{{ x.domain }}</td><td class="muted small">{{ x.detected }}</td><td class="small">{{ x.message }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</template>
