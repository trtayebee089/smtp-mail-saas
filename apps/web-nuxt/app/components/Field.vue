<script setup lang="ts">
defineProps<{ label: string; hint?: string }>();
const slots = useSlots();
</script>

<template>
  <div class="field">
    <label>{{ label }}</label>
    <slot />
    <div v-if="hint || slots.hint" class="hint"><slot name="hint">{{ hint }}</slot></div>
  </div>
</template>
