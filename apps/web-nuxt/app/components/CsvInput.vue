<script setup lang="ts">
/** Reads a CSV file chosen by the user into text (never uploaded until submit). */
defineProps<{ placeholder: string }>();
const model = defineModel<string>({ required: true });
async function pick(e: Event) {
  const f = (e.target as HTMLInputElement).files?.[0];
  if (f) model.value = await f.text();
}
</script>

<template>
  <div class="stack" style="gap: 8px">
    <input type="file" accept=".csv,text/csv" class="input" style="padding-top: 5px" @change="pick">
    <textarea v-model="model" class="textarea" rows="8" :placeholder="placeholder" spellcheck="false" />
  </div>
</template>
